package ru.pechenev.familymovies

import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.tween
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import org.json.JSONObject

@Composable
internal fun LibraryPage(state: CinemaState, send: Send) {
    val jobs = state.tab == "downloads"
    val entries = if (jobs) state.downloads.objects() else state.files.objects()
    fun remove(kind: String, target: String) {
        send("prepare-removal", mapOf("kind" to kind, "target" to target))
    }
    LazyColumn(
        Modifier.fillMaxSize(), verticalArrangement = Arrangement.spacedBy(14.dp),
        contentPadding = PaddingValues(start = 16.dp, end = 16.dp, top = 18.dp, bottom = 32.dp)
    ) {
        item {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text(if (jobs) "Загрузки" else "Файлы", Modifier.weight(1f),
                    style = MaterialTheme.typography.headlineMedium, fontWeight = FontWeight.Bold)
                TextButton({ send(state.tab, emptyMap()) }, enabled = !state.loading) { Text("Обновить") }
            }
            if (!jobs) Text("SSD  ·  Фильмы", color = Fog)
        }
        if (entries.isEmpty() && !state.loading && state.error.isBlank()) item {
            Text(if (jobs) "Загрузок пока нет." else "Здесь появятся скачанные фильмы.", color = Fog)
            TextButton({ send("tab", mapOf("tab" to "search")) }) { Text("Перейти к поиску") }
        }
        items(entries, key = { if (jobs) it.s("id") else it.s("name") }) { item ->
            Surface(color = CardColor, shape = RoundedCornerShape(22.dp)) {
                Column(Modifier.fillMaxWidth().padding(16.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                    Text(item.s("name"), fontWeight = FontWeight.Bold, lineHeight = 22.sp)
                    if (jobs) Download(item, !state.loading, ::remove)
                    else Row(verticalAlignment = Alignment.CenterVertically) {
                        Text(humanBytes(item.optLong("size")), Modifier.weight(1f), color = Fog)
                        TextButton({ remove("file", item.s("name")) }, enabled = !state.loading) {
                            Text("Удалить с SSD", color = Coral)
                        }
                    }
                }
            }
        }
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun Download(job: JSONObject, enabled: Boolean, remove: (String, String) -> Unit) {
    val done = job.s("state") == "done"
    val canDelete = job.optBoolean("canDelete")
    val progress by animateFloatAsState(
        targetValue = job.optDouble("progress", 0.0).toFloat().coerceIn(0f, 100f) / 100f,
        animationSpec = tween(600), label = "Ход загрузки"
    )
    Row(verticalAlignment = Alignment.CenterVertically) {
        Column(Modifier.weight(1f)) {
            Text(job.s("label"), color = if (done) Mint else Fog)
            if (job.s("size") != "—") Text(job.s("size"), color = Fog, style = MaterialTheme.typography.bodySmall)
        }
        Text(job.s("percent"), color = if (done) Mint else Sand, fontSize = 25.sp, fontWeight = FontWeight.Bold)
    }
    if (!done) {
        LinearProgressIndicator(progress = { progress }, modifier = Modifier.fillMaxWidth().height(8.dp).clip(RoundedCornerShape(8.dp)),
            trackColor = MaterialTheme.colorScheme.surfaceVariant, color = Mint)
        FlowRow(horizontalArrangement = Arrangement.spacedBy(10.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            listOf("speed" to "Скорость", "left" to "Осталось", "eta" to "До конца").forEach { (key, label) ->
                Column(Modifier.widthIn(min = 83.dp)) {
                    Text(label, color = Fog, style = MaterialTheme.typography.bodySmall)
                    Text(job.s(key), fontWeight = FontWeight.SemiBold, style = MaterialTheme.typography.bodyMedium)
                }
            }
        }
    }
    FlowRow(horizontalArrangement = Arrangement.spacedBy(10.dp)) {
        if (canDelete) TextButton(
            { remove("torrent-data", job.s("id")) }, enabled = enabled, contentPadding = PaddingValues(0.dp)
        ) { Text("Удалить загрузку", color = Coral) }
        if (done || !canDelete) TextButton(
            { remove("torrent", job.s("id")) }, enabled = enabled, contentPadding = PaddingValues(0.dp)
        ) { Text("Убрать из списка") }
    }
}

@Composable
internal fun RemovalDialog(state: CinemaState, send: Send) {
    val item = state.removal ?: return
    val detach = item.s("kind") == "torrent"
    val file = item.s("kind") == "file"
    fun close() { if (!state.loading) send("dismissRemoval", emptyMap()) }
    AlertDialog(
        onDismissRequest = ::close,
        title = { Text(when {
            detach -> "Убрать из списка?"
            file -> "Удалить файл с SSD?"
            else -> "Удалить загрузку и файлы?"
        }) },
        text = {
            Column(Modifier.verticalScroll(rememberScrollState()), verticalArrangement = Arrangement.spacedBy(12.dp)) {
                Text(item.s("name"), color = Paper, fontWeight = FontWeight.SemiBold)
                Text(when {
                    detach -> "Загрузка исчезнет из списка. Все файлы останутся на SSD."
                    file -> "Этот файл будет удалён с SSD без возможности восстановления."
                    else -> "Загрузка и все её файлы, включая недокачанные, будут удалены с SSD. Отменить это действие нельзя."
                })
                if (state.error.isNotBlank()) Text(state.error, color = Coral)
                if (state.loading) LinearProgressIndicator(Modifier.fillMaxWidth())
            }
        },
        dismissButton = { TextButton(::close, enabled = !state.loading) { Text("Отмена") } },
        confirmButton = {
            Button(
                { send("confirm-removal", mapOf("ticket" to item.s("ticket"))) },
                enabled = !state.loading && item.s("ticket").isNotBlank(),
                colors = ButtonDefaults.buttonColors(containerColor = if (detach) Mint else Coral, contentColor = Ink)
            ) { Text(if (detach) "Убрать" else "Удалить") }
        }
    )
}
