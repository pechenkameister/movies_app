package ru.pechenev.familymovies

import androidx.compose.foundation.*
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp

@OptIn(ExperimentalMaterial3Api::class, ExperimentalLayoutApi::class)
@Composable
internal fun MovieSheet(state: CinemaState, send: Send, poster: Poster) {
    val detail = state.details ?: return
    val movie = detail.optJSONObject("item") ?: return
    val releases = detail.optJSONArray("releases")?.objects().orEmpty()
    val params = mapOf("media_type" to movie.s("type"), "media_id" to movie.s("id"))
    val favorite = state.favorites.objects().any { it.identity() == movie.identity() }
    var releaseId by rememberSaveable(movie.identity()) { mutableStateOf("") }
    val confirm = releases.firstOrNull { it.s("id") == releaseId }
    val busy by rememberUpdatedState(state.loading)
    val sheet = rememberModalBottomSheetState(
        skipPartiallyExpanded = true,
        confirmValueChange = { !busy || it != SheetValue.Hidden }
    )
    ModalBottomSheet(
        onDismissRequest = { if (!busy) send("dismiss", emptyMap()) },
        sheetState = sheet, containerColor = Ink, contentColor = Paper
    ) {
        Column(Modifier.fillMaxWidth().fillMaxHeight(.95f)) {
            Row(Modifier.padding(start = 20.dp, end = 10.dp), verticalAlignment = Alignment.CenterVertically) {
                Text(movie.s("title"), Modifier.weight(1f), maxLines = 2,
                    style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold,
                    overflow = TextOverflow.Ellipsis)
                IconButton(
                    { send("favorite", mapOf("type" to movie.s("type"), "id" to movie.s("id"))) },
                    Modifier.semantics { contentDescription = if (favorite) "Убрать из избранного" else "В избранное" }
                ) { Mark(if (favorite) "saved" else "save", Sand) }
                IconButton({ send("dismiss", emptyMap()) }, enabled = !state.loading,
                    modifier = Modifier.semantics { contentDescription = "Закрыть карточку" }) { Mark("close", Fog) }
            }
            if (state.loading) LinearProgressIndicator(Modifier.fillMaxWidth())
            if (state.error.isNotBlank() && state.preview == null) Row(
                Modifier.padding(start = 20.dp, end = 12.dp), verticalAlignment = Alignment.CenterVertically
            ) {
                Text(state.error, Modifier.weight(1f), color = Coral)
                TextButton({ send("clearMessage", emptyMap()) }) { Text("Понятно") }
            }
            LazyColumn(
                Modifier.weight(1f), contentPadding = PaddingValues(start = 18.dp, end = 18.dp, bottom = 32.dp, top = 14.dp),
                verticalArrangement = Arrangement.spacedBy(12.dp)
            ) {
                item {
                    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(16.dp)) {
                        Artwork(movie, Modifier.width(92.dp), poster)
                        Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                            if (movie.s("original_title").isNotBlank() && movie.s("original_title") != movie.s("title"))
                                Text(movie.s("original_title"), style = MaterialTheme.typography.titleMedium)
                            Text(movie.mediaLabel(), color = Fog)
                            if (movie.s("rating").isNotBlank()) Text("★ " + movie.s("rating") + "  TMDB",
                                color = Sand, fontWeight = FontWeight.Bold)
                        }
                    }
                }
                if (movie.s("synopsis").isNotBlank()) item {
                    var expanded by rememberSaveable(movie.identity()) { mutableStateOf(false) }
                    var clipped by remember { mutableStateOf(false) }
                    Text(movie.s("synopsis"), color = Fog, maxLines = if (expanded) Int.MAX_VALUE else 4,
                        overflow = TextOverflow.Ellipsis, lineHeight = 22.sp,
                        onTextLayout = { if (!expanded) clipped = it.hasVisualOverflow })
                    if (clipped || expanded) TextButton({ expanded = !expanded }, contentPadding = PaddingValues(0.dp)) {
                        Text(if (expanded) "Свернуть" else "Читать дальше")
                    }
                }
                item {
                    Text("Раздачи", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
                    if (releases.isEmpty()) Text("Пока нет доступных раздач.", color = Fog)
                    else FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        listOf("quality" to "Качество", "size" to "Размер", "seeds" to "Сиды").forEach { (key, name) ->
                            val current = key == state.sort
                            val desc = state.dir == "desc"
                            FilterChip(
                                selected = current, enabled = !state.loading,
                                onClick = {
                                    val dir = if (current && desc) "asc" else "desc"
                                    send("details", params + mapOf("sort" to key, "dir" to dir))
                                }, label = { Text(name + if (!current) "" else if (desc) " ↓" else " ↑") }
                            )
                        }
                    }
                }
                items(releases, key = { it.s("id") }) { release ->
                    Surface(color = CardColor, shape = RoundedCornerShape(20.dp)) {
                        Column(Modifier.fillMaxWidth().padding(15.dp), verticalArrangement = Arrangement.spacedBy(9.dp)) {
                            FlowRow(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                                if (release.s("quality").isNotEmpty())
                                    Text(release.s("quality"), color = Sand, fontWeight = FontWeight.Bold)
                                if (release.optLong("size") > 0) Text(humanBytes(release.optLong("size")), fontWeight = FontWeight.SemiBold)
                                if (release.s("seeds").isNotBlank()) Text("Сиды " + release.s("seeds"), color = Mint)
                            }
                            Text(release.s("title"), style = MaterialTheme.typography.bodyMedium, lineHeight = 20.sp)
                            Row(verticalAlignment = Alignment.CenterVertically) {
                                Text(release.s("tracker"), Modifier.weight(1f), color = Fog,
                                    style = MaterialTheme.typography.bodySmall)
                                Button({ releaseId = release.s("id") }, enabled = !state.loading) {
                                    Text(if (movie.s("type") == "tv") "Выбрать" else "Скачать")
                                }
                            }
                        }
                    }
                }
            }
        }
        if (confirm != null && state.preview == null) {
            val tv = movie.s("type") == "tv"
            AlertDialog(
                onDismissRequest = { releaseId = "" },
                title = { Text(if (tv) "Открыть раздачу?" else "Скачать на Giga?") },
                text = {
                    Column(Modifier.verticalScroll(rememberScrollState()), verticalArrangement = Arrangement.spacedBy(12.dp)) {
                        Text(confirm.s("title"))
                        if (confirm.optLong("size") > 0L) Text(humanBytes(confirm.optLong("size")), color = Sand)
                        if (tv) Text("Если источник сообщает список серий, вы сможете выбрать нужные.")
                    }
                },
                dismissButton = { TextButton({ releaseId = "" }) { Text("Отмена") } },
                confirmButton = {
                    Button({
                        releaseId = ""
                        send("catalog-download", params + mapOf("target" to confirm.s("id")))
                    }, enabled = !state.loading) { Text(if (tv) "Продолжить" else "Скачать") }
                }
            )
        }
    }
}

@Composable
internal fun PreviewDialog(state: CinemaState, send: Send) {
    val preview = state.preview ?: return
    val movie = state.details?.optJSONObject("item") ?: return
    val whole = preview.s("status") == "confirm-whole"
    val files = preview.optJSONArray("files")?.objects().orEmpty()
    var selected by rememberSaveable(preview.s("preview")) { mutableStateOf(intArrayOf()) }
    val indices = selected.toSet()
    val total = files.filter { it.optInt("index") in indices }.sumOf { it.optLong("size", 0) }
    fun close() { if (!state.loading) send("dismissPreview", emptyMap()) }
    AlertDialog(
        onDismissRequest = ::close,
        title = { Text(if (whole) "Скачать всё?" else "Выберите серии") },
        text = {
            Column {
                Text(movie.s("title"), color = Sand, maxLines = 2, overflow = TextOverflow.Ellipsis)
                if (whole) {
                    Text("Источник не передал список файлов. На SSD скачается вся раздача, включая все серии.",
                        Modifier.padding(top = 14.dp))
                } else {
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Text("Выбрано " + selected.size + " из " + files.size, Modifier.weight(1f))
                        TextButton({
                            selected = if (indices.size == files.size) intArrayOf() else files.map { it.getInt("index") }.toIntArray()
                        }, enabled = !state.loading && files.isNotEmpty()) {
                            Text(if (indices.size == files.size) "Снять все" else "Все")
                        }
                    }
                    if (total > 0L) Text(humanBytes(total), color = Mint)
                    LazyColumn(Modifier.heightIn(max = 335.dp).weight(1f, fill = false)) {
                        items(files, key = { it.getInt("index") }) { entry ->
                            val index = entry.getInt("index")
                            val checked = index in indices
                            Row(
                                Modifier.fillMaxWidth().toggleable(checked, enabled = !state.loading, role = Role.Checkbox) {
                                    selected = (if (it) indices + index else indices - index).toIntArray()
                                }.padding(vertical = 10.dp), verticalAlignment = Alignment.CenterVertically
                            ) {
                                Checkbox(checked, onCheckedChange = null)
                                Column(Modifier.padding(start = 12.dp)) {
                                    Text(entry.s("name"), style = MaterialTheme.typography.bodyMedium)
                                    Text(humanBytes(entry.optLong("size")), color = Fog, style = MaterialTheme.typography.bodySmall)
                                }
                            }
                        }
                    }
                }
                if (state.error.isNotBlank()) Text(state.error, color = Coral)
                if (state.loading) LinearProgressIndicator(Modifier.fillMaxWidth())
            }
        },
        dismissButton = { TextButton(::close, enabled = !state.loading) { Text("Отмена") } },
        confirmButton = {
            Button({
                if (whole) send("catalog-download-whole", mapOf(
                    "media_type" to movie.s("type"), "media_id" to movie.s("id"), "target" to preview.s("target")
                )) else send("download-files", mapOf(
                    "pick" to preview.s("pick"), "preview" to preview.s("preview"), "files" to selected.joinToString(",")
                ))
            }, enabled = !state.loading && (if (whole) preview.s("target").isNotBlank() else selected.isNotEmpty())) {
                Text(if (whole) "Скачать всё" else "Скачать")
            }
        }
    )
}
