package ru.pechenev.familymovies

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import kotlinx.coroutines.*
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import org.json.JSONArray
import org.json.JSONObject

data class CinemaState(
    val paired: Boolean = false, val loading: Boolean = true, val tab: String = "search",
    val query: String = "", val results: JSONArray = JSONArray(), val details: JSONObject? = null,
    val preview: JSONObject? = null, val downloads: JSONArray = JSONArray(), val files: JSONArray = JSONArray(),
    val error: String = "", val message: String = "", val code: String = "", val searched: Boolean = false,
    val removal: JSONObject? = null, val history: List<String> = emptyList(), val favorites: JSONArray = JSONArray(),
    val sort: String = "seeds", val dir: String = "desc"
)

internal interface Library {
    fun read(key: String): JSONArray
    fun write(key: String, value: JSONArray)
}

internal class CinemaModel(private val api: CinemaApi, private val local: Library) : ViewModel() {
    private val current = MutableStateFlow(CinemaState())
    val state = current.asStateFlow()
    private var screen: CinemaState
        get() = current.value
        set(value) { current.value = value }
    private var request: Job? = null
    private var poll: Job? = null
    private var visible = false
    private val serial = Mutex()
    private var initialized = false

    fun foreground(on: Boolean) {
        visible = on
        if (!on) { poll?.cancel(); return }
        if (!initialized || !screen.paired) run("session")
        else if (screen.tab != "search" && screen.removal == null) run(screen.tab, silent = true)
        else schedule()
    }

    private fun schedule() {
        poll?.cancel()
        if (!visible || screen.loading || screen.removal != null || !screen.paired ||
            screen.tab != "downloads" || screen.downloads.objects().none { it.optBoolean("active") }) return
        poll = viewModelScope.launch {
            delay(if (screen.error.isEmpty()) 2000L else 8000L)
            run("downloads", silent = true)
        }
    }

    fun send(event: String, p: Map<String,String>) {
        when (event) {
            "clearMessage" -> screen = screen.copy(error = "", message = "")
            "clearHistory" -> {
                local.write("history", JSONArray())
                screen = screen.copy(history = emptyList())
            }
            "favorite" -> {
                val key = p["type"] + "/" + p["id"]
                val items = screen.favorites.objects().toMutableList()
                if (!items.removeAll { it.identity() == key }) {
                    val item = (listOfNotNull(screen.details?.optJSONObject("item")) + screen.results.objects())
                        .firstOrNull { it.identity() == key } ?: return
                    items.add(0, item)
                }
                val favorites = JSONArray(items)
                local.write("favorites", favorites)
                screen = screen.copy(favorites = favorites)
            }
            else -> {
                if (screen.loading) return
                when (event) {
                    "clearSearch" -> screen = screen.copy(query = "", results = JSONArray(), searched = false, error = "")
                    "dismiss" -> screen = screen.copy(details = null, preview = null, error = "")
                    "dismissPreview" -> screen = screen.copy(preview = null, error = "")
                    "dismissRemoval" -> { screen = screen.copy(removal = null, error = ""); schedule() }
                    "tab" -> {
                        val tab = p["tab"] ?: return
                        if (tab !in setOf("search","downloads","files")) return
                        poll?.cancel()
                        screen = screen.copy(tab = tab, error = "", message = "", removal = null)
                        if (tab != "search") run(tab)
                    }
                    "retry" -> run("session")
                    "logout" -> run("family-logout")
                    "search" -> {
                        val text = p["q"]?.trim()?.take(120) ?: return
                        if (text.isNotEmpty()) run("search", mapOf("q" to text))
                    }
                    else -> run(event, p)
                }
            }
        }
    }

    private fun run(action: String, params: Map<String,String> = emptyMap(), silent: Boolean = false) {
        if (request?.isActive == true && screen.loading) return
        request?.cancel()
        poll?.cancel()
        if (!silent) screen = screen.copy(loading = true, error = "", message = "")
        request = viewModelScope.launch {
            try {
                val response = serial.withLock { api.call(action, params) }
                ensureActive()
                initialized = true
                handle(action, params, response)
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                val message = when {
                    e is javax.net.ssl.SSLException -> "Не удалось проверить защищённое соединение с Giga. Проверьте домашнюю сеть и дату на телефоне."
                    e is CinemaError -> e.message.orEmpty()
                    action in setOf("catalog-download", "catalog-download-whole", "download-files", "confirm-removal") ->
                        "Ответ Giga не получен. Проверьте список перед повтором."
                    else -> "Нет ответа от Giga. Проверьте подключение к домашнему Wi-Fi."
                }
                screen = screen.copy(error = message)
            } finally {
                if (isActive) {
                    screen = screen.copy(loading = false)
                    schedule()
                }
            }
        }
    }

    private suspend fun handle(action: String, p: Map<String,String>, reply: JSONObject) {
        when (reply.getString("status")) {
            "pair-required" -> screen = CinemaState(loading = false, code = reply.optString("code"))
            "ready" -> {
                val history = local.read("history")
                screen = CinemaState(paired = true, favorites = local.read("favorites"),
                    history = (0 until history.length()).map { history.getString(it) })
            }
            "ok" -> when (action) {
                "search" -> {
                    val q = p.getValue("q")
                    val history = (listOf(q) + screen.history.filterNot { it.equals(q, true) }).take(8)
                    local.write("history", JSONArray(history))
                    screen = screen.copy(query = q, searched = true, history = history, results = reply.getJSONArray("items"))
                }
                "details" -> screen = screen.copy(details = reply, sort = p["sort"] ?: "seeds", dir = p["dir"] ?: "desc")
                "files" -> screen = screen.copy(files = reply.getJSONArray("files"), error = "")
                "downloads" -> screen = screen.copy(downloads = reply.getJSONArray("torrents"), error = "")
            }
            "select-files", "confirm-whole" -> screen = screen.copy(preview = reply.put("target", p.getValue("target")))
            "confirm-removal" -> screen = screen.copy(removal = reply)
            "queued", "already-added", "removed" -> {
                val (tab, message) = when (reply.getString("status")) {
                    "removed" -> screen.tab to reply.getString("message")
                    "queued" -> "downloads" to "Добавлено в очередь"
                    else -> "downloads" to "Уже есть в загрузках"
                }
                screen = screen.copy(details = null, preview = null, removal = null, tab = tab, message = message)
                // Never retry a mutation if the follow-up read fails.
                val fresh = serial.withLock { api.call(tab) }
                if (fresh.optString("status") !in setOf("ok","pair-required")) throw CinemaError("Обновите список.")
                handle(tab, emptyMap(), fresh)
            }
            else -> throw CinemaError("Проверьте версию сервера Giga.")
        }
    }
}
