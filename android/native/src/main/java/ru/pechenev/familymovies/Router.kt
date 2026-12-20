package ru.pechenev.familymovies

import android.content.Context
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import okhttp3.CertificatePinner
import okhttp3.ConnectionSpec
import java.security.cert.CertificateFactory
import java.security.cert.X509Certificate
import javax.net.ssl.SSLContext
import javax.net.ssl.TrustManagerFactory
import javax.net.ssl.X509TrustManager
import okhttp3.Cookie
import okhttp3.FormBody
import okhttp3.HttpUrl.Companion.toHttpUrl
import okhttp3.OkHttpClient
import okhttp3.Request
import org.json.JSONObject
import java.io.IOException
import java.security.KeyStore
import java.util.concurrent.TimeUnit
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

internal const val HOME = "https://192.168.1.1:9443/giga-family.php"
internal val posterUrl = Regex("""https://image\.tmdb\.org/t/p/w500/[a-zA-Z0-9_-]{1,120}\.(?i:jpg|png|jpeg|webp)""")
internal class CinemaError(message: String) : IOException(message)
internal interface DeviceStore {
    fun read(): String?
    fun save(token: String?)
}

// The pairing token is the only cookie that must survive a process restart.
internal class DeviceVault(context: Context) : DeviceStore {
    private val prefs = context.getSharedPreferences("cinema-auth-v3", Context.MODE_PRIVATE)
    init {
        context.getSharedPreferences("cinema-auth", Context.MODE_PRIVATE).edit().remove("device").apply()
    }
    private val alias = "cinema-giga-v3"
    private fun key(): SecretKey {
        val store = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        (store.getKey(alias, null) as? SecretKey)?.let { return it }
        return KeyGenerator.getInstance("AES", "AndroidKeyStore").run {
            init(KeyGenParameterSpec.Builder(alias, KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
                .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
                .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE).build())
            generateKey()
        }
    }

    override fun read(): String? {
        val saved = prefs.getString("device", null) ?: return null
        return runCatching {
            val bytes = Base64.decode(saved, Base64.NO_WRAP)
            val cipher = Cipher.getInstance("AES/GCM/NoPadding")
            cipher.init(Cipher.DECRYPT_MODE, key(), GCMParameterSpec(128, bytes, 0, 12))
            String(cipher.doFinal(bytes, 12, bytes.size - 12), Charsets.UTF_8)
        }.getOrNull()
    }

    override fun save(token: String?) {
        val encrypted = token?.let {
            val cipher = Cipher.getInstance("AES/GCM/NoPadding")
            cipher.init(Cipher.ENCRYPT_MODE, key())
            Base64.encodeToString(cipher.iv + cipher.doFinal(it.toByteArray()), Base64.NO_WRAP)
        }
        if (!prefs.edit().putString("device", encrypted).commit())
            throw CinemaError("Не удалось сохранить подключение на телефоне.")
    }
}

internal interface CinemaApi {
    suspend fun call(action: String, params: Map<String, String> = emptyMap()): JSONObject
}

internal fun routerClient(context: Context): OkHttpClient =
    context.resources.openRawResource(R.raw.giga_router).use {
        routerClient(CertificateFactory.getInstance("X.509").generateCertificate(it) as X509Certificate)
    }

// This trust store belongs exclusively to the Giga connection, never to the poster loader.
internal fun routerClient(cert: X509Certificate): OkHttpClient {
    val store = KeyStore.getInstance(KeyStore.getDefaultType()).apply {
        load(null, null)
        setCertificateEntry("giga", cert)
    }
    val manager = TrustManagerFactory.getInstance(TrustManagerFactory.getDefaultAlgorithm())
        .apply { init(store) }.trustManagers.filterIsInstance<X509TrustManager>().single()
    val tls = SSLContext.getInstance("TLS").apply { init(null, arrayOf(manager), null) }
    val endpoint = HOME.toHttpUrl()
    return OkHttpClient.Builder()
        .sslSocketFactory(tls.socketFactory, manager)
        .certificatePinner(CertificatePinner.Builder().add(endpoint.host, CertificatePinner.pin(cert)).build())
        .connectionSpecs(listOf(ConnectionSpec.MODERN_TLS))
        .addInterceptor { chain ->
            val url = chain.request().url
            if (url.newBuilder().query(null).build() != endpoint)
                throw CinemaError("Неверный адрес кинотеатра.")
            try { cert.checkValidity() } catch (_: java.security.cert.CertificateException) {
                throw CinemaError("Проверьте дату телефона и срок сертификата Giga.")
            }
            chain.proceed(chain.request())
        }
        .connectTimeout(5, TimeUnit.SECONDS).readTimeout(40, TimeUnit.SECONDS)
        .callTimeout(50, TimeUnit.SECONDS).retryOnConnectionFailure(false)
        .followRedirects(false).followSslRedirects(false).proxy(java.net.Proxy.NO_PROXY).build()
}

internal class Router(
    private val vault: DeviceStore,
    private val client: OkHttpClient
) : CinemaApi {
    private val device = "giganative_device"
    private val cookieLengths = mapOf(device to 64, "giganative" to 48,
        "giganative_login" to 48, "giganative_pair" to 64)
    private val jar by lazy {
        mutableMapOf<String,String>().apply {
            vault.read()?.takeIf { it.matches(Regex("[a-f0-9]{64}")) }?.let { put(device,it) }
        }
    }
    private var csrf = ""
    private val reads = setOf("session","search","details","downloads","files")
    private val writes = setOf("family-pair-request","family-pair-claim","family-logout",
        "catalog-download","catalog-download-whole","download-files","prepare-removal","confirm-removal")

    override suspend fun call(action: String, params: Map<String,String>): JSONObject = withContext(Dispatchers.IO) {
        require(action in reads || action in writes)
        if (action in writes && csrf.isEmpty()) {
            val session = request("session", emptyMap())
            if (session.optString("status") != "ready" && !action.startsWith("family-pair-"))
                return@withContext session
        }
        request(action, params)
    }

    private fun request(action: String, params: Map<String,String>): JSONObject {
        val endpoint = HOME.toHttpUrl()
        val builder = Request.Builder().header("X-Giga-Native","3").header("Accept","application/json")
        if (jar.isNotEmpty()) builder.header("Cookie", jar.entries.joinToString("; ") { "${it.key}=${it.value}" })
        if (action in reads) {
            val url = endpoint.newBuilder().addQueryParameter("action",action)
            params.forEach { (k,v) -> url.addQueryParameter(k,v) }
            builder.url(url.build())
        } else {
            val form = FormBody.Builder().add("action",action).add("csrf",csrf)
            params.forEach { (k,v) ->
                require(k !in setOf("action","csrf"))
                if (k == "files") {
                    val ids = v.split(',').distinct()
                    require(ids.isNotEmpty() && ids.all { it.toIntOrNull()?.let { n -> n >= 0 } == true })
                    ids.forEach { form.add("files[]",it) }
                } else form.add(k,v)
            }
            builder.url(endpoint).post(form.build())
        }
        client.newCall(builder.build()).execute().use { response ->
            if (response.header("X-Giga-Native") != "3" || response.body?.contentType()?.subtype != "json")
                throw CinemaError("Giga не отвечает в формате приложения 2.1. Проверьте домашнюю сеть и версию сервера.")
            val source = response.body!!.source()
            if (source.request(4L * 1024 * 1024 + 1)) throw CinemaError("Ответ Giga слишком большой.")
            val data = JSONObject(source.readUtf8())
            val status = data.getString("status")
            val token = data.getString("csrf")
            if (!token.matches(Regex("[0-9a-f]{48}"))) throw CinemaError("Проверьте версию сервера Giga.")
            for (cookie in Cookie.parseAll(endpoint, response.headers)) {
                if (!cookie.secure || !cookie.httpOnly || !cookie.hostOnly || cookie.path != endpoint.encodedPath) continue
                val n = cookie.name
                val length = cookieLengths[n] ?: continue
                val value = cookie.value.takeIf { cookie.expiresAt > System.currentTimeMillis() &&
                    it.matches(Regex("[0-9a-f]{$length}")) }
                if (jar[n] == value) continue
                if (n == device) vault.save(value)
                if (value == null) jar.remove(n) else jar[n] = value
            }
            if (status == "pair-required" && jar.containsKey(device)) {
                vault.save(null)
                jar.remove(device)
                jar.remove("giganative")
            }
            csrf = token
            if (status == "error" || (!response.isSuccessful && status != "pair-required"))
                throw CinemaError(data.optString("message","Не удалось выполнить действие."))
            return data
        }
    }
}
