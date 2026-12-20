package ru.pechenev.familymovies

import kotlinx.coroutines.*
import kotlinx.coroutines.test.*
import okhttp3.*
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.ResponseBody.Companion.toResponseBody
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.*
import org.junit.Test

@OptIn(ExperimentalCoroutinesApi::class)
class CinemaTest {
    private class Fake : Library, CinemaApi {
        val actions = mutableListOf<String>()
        val storage = mutableMapOf<String, JSONArray>()
        override fun read(key: String) = storage[key] ?: JSONArray()
        override fun write(key: String, value: JSONArray) { storage[key] = value }
        override suspend fun call(action: String, params: Map<String, String>): JSONObject {
            actions += action
            return JSONObject(when (action) {
                "session" -> """{"status":"ready"}"""
                "downloads" -> """{"status":"ok","torrents":[{"active":true,"id":"job"}]}"""
                "files" -> """{"status":"ok","files":[]}"""
                "search" -> """{"status":"ok","items":[{"type":"tv","id":"7","title":"Сезоны"}]}"""
                "details" -> """{"status":"ok","item":{"type":"tv","id":"7"},"releases":[]}"""
                "catalog-download" -> """{"status":"select-files","pick":"test","preview":"nonce"}"""
                "download-files" -> """{"status":"queued"}"""
                "prepare-removal" -> """{"status":"confirm-removal","ticket":"x"}"""
                "confirm-removal" -> """{"status":"removed","message":"Готово"}"""
                else -> error(action)
            })
        }
    }

    @Test fun tabsPollingAndConfirmation() = runTest {
        Dispatchers.setMain(StandardTestDispatcher(testScheduler))
        try {
            val fake = Fake()
            val m = CinemaModel(fake,fake)
            fun send(action: String, vararg p: Pair<String,String>) { m.send(action,mapOf(*p)); runCurrent() }
            m.foreground(true); runCurrent()
            assertTrue(m.state.value.paired)
            send("search","q" to "Сезоны")
            send("favorite","type" to "tv","id" to "7")
            assertEquals(1,fake.read("favorites").length())
            send("details","media_type" to "tv","media_id" to "7","sort" to "quality","dir" to "asc")
            assertEquals(listOf("session","search","details"),fake.actions)
            send("catalog-download","target" to "release")
            assertNotNull(m.state.value.preview)
            send("download-files","files" to "2")
            assertEquals("downloads",m.state.value.tab)
            assertEquals(1,fake.actions.count { it == "download-files" })
            advanceTimeBy(1999); runCurrent()
            assertEquals(1,fake.actions.count { it == "downloads" })
            advanceTimeBy(1); runCurrent()
            assertEquals(2,fake.actions.count { it == "downloads" })
            m.foreground(false); advanceTimeBy(10000); runCurrent()
            assertEquals(2,fake.actions.count { it == "downloads" })
            m.foreground(true); runCurrent()
            assertEquals(3,fake.actions.count { it == "downloads" })
            send("prepare-removal","kind" to "torrent-data","target" to "job")
            advanceTimeBy(5000); runCurrent()
            assertEquals("prepare-removal",fake.actions.last())
            send("dismissRemoval")
            assertFalse(fake.actions.contains("confirm-removal"))
            send("tab","tab" to "search")
            advanceTimeBy(5000); runCurrent()
            assertEquals("Сезоны",m.state.value.query)
            assertEquals("prepare-removal",fake.actions.last())
            m.foreground(false)
        } finally { Dispatchers.resetMain() }
    }

    @Test fun actualRequestContract() = runBlocking {
        val requests = mutableListOf<Request>()
        val saved = object : DeviceStore {
            var stored: String? = "e".repeat(64)
            override fun read() = stored
            override fun save(token: String?) { stored = token }
        }
        val http = OkHttpClient.Builder().addInterceptor { chain ->
            val req = chain.request()
            requests.add(req)
            Response.Builder().request(req).code(200).message("OK").protocol(Protocol.HTTP_1_1)
                .header("X-Giga-Native","3")
                .addHeader("Set-Cookie","giganative=" + "a".repeat(48) + "; Path=/giga-family.php; Secure; HttpOnly; SameSite=Strict")
                .body("""{"status":"ready","csrf":"${"b".repeat(48)}"}""".toResponseBody("application/json; charset=utf-8".toMediaType())).build()
        }.build()
        val r = Router(saved,http)
        r.call("session")
        r.call("search",mapOf("q" to "Я & ты"))
        r.call("download-files",mapOf("pick" to "pick1", "preview" to "x", "files" to "2,5"))
        assertTrue(requests.all { it.url.host=="192.168.1.1" && it.url.isHttps && it.url.port==9443 && it.header("X-Giga-Native")=="3" })
        assertEquals("Я & ты",requests[1].url.queryParameter("q"))
        assertTrue(requests[2].header("Cookie")!!.contains("giganative=" + "a".repeat(48)))
        val form=requests.last().body as FormBody
        val args=(0 until form.size).map { form.name(it) to form.value(it) }
        assertEquals(listOf("2","5"),args.filter { it.first=="files[]" }.map { it.second })
        assertEquals("b".repeat(48),args.toMap()["csrf"])
        assertTrue(posterUrl.matches("https://image.tmdb.org/t/p/w500/title.jpg"))
        assertFalse(posterUrl.matches("https://image.tmdb.org.example.net/t/p/w500/title.jpg"))
    }
}
