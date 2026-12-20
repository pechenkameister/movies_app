package ru.pechenev.familymovies

import java.io.IOException
import kotlinx.coroutines.runBlocking
import okhttp3.*
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.Assert.*
import org.junit.Test

class DeviceTest {
    @Test fun onlyDeviceSurvivesRestartAndNetworkLossButRevocationClearsIt() = runBlocking {
        val store = object : DeviceStore {
            var value: String? = null
            override fun read() = value
            override fun save(token: String?) { value = token }
        }
        var mode = 0
        val sent = mutableListOf<String?>()
        val token = "b".repeat(64)
        val http = OkHttpClient.Builder().addInterceptor { chain ->
            val request = chain.request()
            sent.add(request.header("Cookie"))
            if (mode == 2) throw IOException("network unavailable")
            val status = if (mode == 3) "pair-required" else "ready"
            val response = Response.Builder().request(request).code(200).message("OK")
                .protocol(Protocol.HTTP_1_1).header("X-Giga-Native", "3")
                .body("""{"status":"$status","csrf":"${"a".repeat(48)}"}""".toResponseBody("application/json".toMediaType()))
            if (mode == 0) {
                val path = "; Path=/giga-family.php; Secure; HttpOnly; SameSite=Strict"
                response.addHeader("Set-Cookie", "giganative_device=$token$path")
                response.addHeader("Set-Cookie", "giganative=" + "a".repeat(48) + path)
                response.addHeader("Set-Cookie", "gigafamily_device=" + "e".repeat(64) + path)
            } else {
                response.addHeader("Set-Cookie", "giganative_device=" + "e".repeat(64) + "; Path=/giga-family.php; HttpOnly")
            }
            response.build()
        }.build()
        Router(store, http).call("session")
        assertEquals(token, store.value)
        mode = 1
        Router(store, http).call("session")
        assertEquals("giganative_device=$token", sent.last())
        assertEquals(token, store.value)
        mode = 2
        try { Router(store, http).call("session"); fail() } catch (_: IOException) {}
        assertEquals(token, store.value)
        mode = 3
        Router(store, http).call("session")
        assertNull(store.value)
        Router(store, http).call("session")
        assertNull(sent.last())
    }
}
