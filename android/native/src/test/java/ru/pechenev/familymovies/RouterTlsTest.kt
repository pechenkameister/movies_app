package ru.pechenev.familymovies

import kotlinx.coroutines.runBlocking
import okhttp3.OkHttpClient
import okhttp3.Request
import org.junit.Assert.*
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import java.io.File
import java.net.InetAddress
import java.net.InetSocketAddress
import java.net.Proxy
import java.net.Socket
import java.net.SocketAddress
import java.security.KeyStore
import java.security.cert.X509Certificate
import java.util.UUID
import java.util.concurrent.FutureTask
import java.util.concurrent.TimeUnit
import javax.net.SocketFactory
import javax.net.ssl.KeyManagerFactory
import javax.net.ssl.SSLContext
import javax.net.ssl.SSLException
import javax.net.ssl.SSLSocket

class RouterTlsTest {
    @get:Rule val temp = TemporaryFolder()

    private class Site(val cert: X509Certificate, val tls: SSLContext)

    // Each run creates two unrelated identities for exactly the same IP address.
    // No production signing material, Android resources or router access.
    private fun site(name: String): Site {
        val dest = File(temp.root, "$name.p12")
        val password = UUID.randomUUID().toString()
        val keytool = File(System.getProperty("java.home"), "bin/keytool")
        val process = ProcessBuilder(
            keytool.absolutePath, "-genkeypair", "-noprompt", "-alias", "server",
            "-keystore", dest.absolutePath, "-storetype", "PKCS12",
            "-storepass:env", "TEST_STORE_PASS", "-keyalg", "EC", "-groupname", "secp256r1",
            "-dname", "CN=router.test", "-ext", "SAN=ip:192.168.1.1", "-validity", "2"
        ).apply {
            environment()["TEST_STORE_PASS"] = password
            redirectErrorStream(true)
        }.start()
        if (!process.waitFor(20, TimeUnit.SECONDS)) {
            process.destroyForcibly()
            error("keytool timed out")
        }
        assertEquals(process.inputStream.bufferedReader().readText(), 0, process.exitValue())
        val store = KeyStore.getInstance("PKCS12").apply {
            dest.inputStream().use { load(it, password.toCharArray()) }
        }
        val km = KeyManagerFactory.getInstance(KeyManagerFactory.getDefaultAlgorithm())
        km.init(store, password.toCharArray())
        val tls = SSLContext.getInstance("TLS").apply { init(km.keyManagers, null, null) }
        return Site(store.getCertificate("server") as X509Certificate, tls)
    }

    // Only the raw TCP destination changes. OkHttp still sees the production
    // URL, verification hostname, pinned key, TLS configuration and interceptors.
    private class Loopback(private val local: SocketAddress) : SocketFactory() {
        override fun createSocket(): Socket = object : Socket(Proxy.NO_PROXY) {
            override fun connect(endpoint: SocketAddress, timeout: Int) {
                val to = endpoint as InetSocketAddress
                check(to.address.hostAddress == "192.168.1.1" && to.port == 9443)
                super.connect(local, timeout)
            }
        }
        override fun createSocket(h: String, p: Int): Socket = error("unexpected socket")
        override fun createSocket(h: String, p: Int, a: InetAddress, n: Int): Socket = error("unexpected socket")
        override fun createSocket(h: InetAddress, p: Int): Socket = error("unexpected socket")
        override fun createSocket(h: InetAddress, p: Int, a: InetAddress, n: Int): Socket = error("unexpected socket")
    }

    private fun exchange(site: Site, pinned: X509Certificate, response: String, call: (OkHttpClient) -> Unit): List<String> {
        val loopback = InetAddress.getByName("127.0.0.1")
        site.tls.serverSocketFactory.createServerSocket(0, 1, loopback).use { listener ->
            listener.soTimeout = 5000
            val task = FutureTask<List<String>> {
                (listener.accept() as SSLSocket).use { peer ->
                    peer.soTimeout = 5000
                    try {
                        peer.startHandshake()
                    } catch (_: SSLException) {
                        // Handshake failed before any HTTP could be received.
                        return@FutureTask emptyList<String>()
                    }
                    val reader = peer.getInputStream().bufferedReader(Charsets.US_ASCII)
                    val headers = generateSequence { reader.readLine() }.takeWhile { it.isNotEmpty() }.toList()
                    if (headers.isNotEmpty()) peer.getOutputStream().write(response.toByteArray())
                    headers
                }
            }
            Thread(task, "local-router-tls").apply { isDaemon = true }.start()
            val client = routerClient(pinned).newBuilder()
                .socketFactory(Loopback(listener.localSocketAddress))
                .callTimeout(5, TimeUnit.SECONDS).build()
            try {
                call(client)
                return task.get(6, TimeUnit.SECONDS)
            } finally {
                client.connectionPool.evictAll()
            }
        }
    }

    @Test fun onlyPinnedRouterGetsDeviceCookieAndRedirectsAreNotFollowed() {
        val router = site("router")
        val other = site("other")
        val token = "b".repeat(64)
        val vault = object : DeviceStore {
            override fun read() = token
            override fun save(token: String?) = error("unexpected credential update")
        }
        val body = """{"status":"ready","csrf":"${"a".repeat(48)}"}"""
        val ok = "HTTP/1.1 200 OK\r\nX-Giga-Native: 3\r\nContent-Type: application/json\r\n" +
            "Connection: close\r\nContent-Length: ${body.length}\r\n\r\n$body"
        val headers = exchange(router, router.cert, ok) { client ->
            val session = runBlocking { Router(vault, client).call("session") }
            assertEquals("ready", session.getString("status"))
        }
        assertEquals("GET /giga-family.php?action=session HTTP/1.1", headers.first())
        assertTrue(headers.contains("Cookie: giganative_device=$token"))
        assertTrue(headers.contains("Host: 192.168.1.1:9443"))

        val intercepted = exchange(other, router.cert, ok) { client ->
            assertThrows(SSLException::class.java) {
                runBlocking { Router(vault, client).call("session") }
            }
        }
        assertTrue("untrusted peer received HTTP", intercepted.isEmpty())

        val redirect = "HTTP/1.1 302 Found\r\nLocation: $HOME?action=files\r\n" +
            "Connection: close\r\nContent-Length: 0\r\n\r\n"
        exchange(router, router.cert, redirect) { client ->
            assertFalse(client.followRedirects)
            assertFalse(client.followSslRedirects)
            val request = Request.Builder().url("$HOME?action=session").build()
            client.newCall(request).execute().use { assertEquals(302, it.code) }
        }
    }
}
