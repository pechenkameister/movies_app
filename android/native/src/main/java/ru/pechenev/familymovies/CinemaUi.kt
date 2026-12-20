package ru.pechenev.familymovies

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.*
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.grid.*
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Alignment
import androidx.compose.ui.BiasAlignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.*
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import org.json.JSONArray
import org.json.JSONObject
import java.util.Locale

internal typealias Send = (String, Map<String, String>) -> Unit
internal typealias Poster = @Composable (String, Modifier) -> Unit
internal val Ink = Color(0xFF0F191E)
internal val CardColor = Color(0xFF1A2931)
internal val Mint = Color(0xFFA8E6C6)
internal val Sand = Color(0xFFFFDDA8)
internal val Fog = Color(0xFFB7C9CB)
internal val Paper = Color(0xFFF9F7EF)
internal val Coral = Color(0xFFFFB3A5)
private val cinemaColors = darkColorScheme(
    primary = Mint, onPrimary = Color(0xFF093623), primaryContainer = Color(0xFF2D5246),
    onPrimaryContainer = Mint, secondary = Sand, secondaryContainer = Color(0xFF315446),
    onSecondaryContainer = Mint, background = Ink, onBackground = Paper, surface = CardColor,
    onSurface = Paper, surfaceVariant = Color(0xFF263940), onSurfaceVariant = Fog, error = Coral,
    outline = Color(0xFF54696B), outlineVariant = Color(0xFF35484E)
)

internal fun JSONArray.objects() = (0 until length()).mapNotNull { optJSONObject(it) }
internal fun JSONObject.s(key: String) = if (isNull(key)) "" else optString(key)
internal fun JSONObject.identity() = s("type") + "/" + s("id")
internal fun JSONObject.mediaLabel() =
    listOf(if (s("type") == "tv") "Сериал" else "Фильм", s("year")).filter(String::isNotBlank).joinToString("  ·  ")
internal fun humanBytes(value: Long): String {
    if (value <= 0L) return "—"
    val i = when {
        value >= 1L.shl(40) -> 4
        value >= 1L.shl(30) -> 3
        value >= 1L.shl(20) -> 2
        value >= 1024L -> 1
        else -> 0
    }
    val suffix = listOf("Б","КБ","МБ","ГБ","ТБ")[i]
    return String.format(Locale.forLanguageTag("ru-RU"), if (i == 0) "%.0f %s" else "%.1f %s", value.toDouble() / (1L shl (10 * i)), suffix)
}

@Composable
fun CinemaApp(state: CinemaState, send: Send, poster: Poster) {
    var about by rememberSaveable { mutableStateOf(false) }
    var logout by rememberSaveable { mutableStateOf(false) }
    val snackbar = remember { SnackbarHostState() }
    val searchScroll = rememberLazyGridState()
    val inDialog = state.details != null || state.removal != null || state.preview != null
    val isHome = state.tab == "search"
    LaunchedEffect(state.message, state.error, inDialog, state.paired) {
        if (!inDialog && state.paired) {
            val text = state.error.ifBlank { state.message }
            if (text.isNotBlank()) {
                snackbar.showSnackbar(text, withDismissAction = true, duration = SnackbarDuration.Long)
                send("clearMessage", emptyMap())
            }
        }
    }
    BackHandler(enabled = state.paired && !inDialog && (!isHome || state.searched)) {
        if (!isHome) send("tab", mapOf("tab" to "search")) else send("clearSearch", emptyMap())
    }
    MaterialTheme(colorScheme = cinemaColors) {
        Scaffold(
            containerColor = Ink, snackbarHost = { SnackbarHost(snackbar) },
            bottomBar = {
                if (state.paired) NavigationBar(containerColor = Color(0xFF14232B), tonalElevation = 0.dp) {
                    listOf("search" to "Поиск", "downloads" to "Загрузки", "files" to "Файлы").forEach { (key, name) ->
                        val selected = state.tab == key
                        NavigationBarItem(
                            selected = selected, enabled = !state.loading || selected,
                            onClick = { if (!selected) send("tab", mapOf("tab" to key)) },
                            icon = { Mark(key, if (selected) Mint else Fog) },
                            label = { Text(name, maxLines = 1) }
                        )
                    }
                }
            }
        ) { inset ->
            Box(
                Modifier.fillMaxSize().background(Brush.verticalGradient(listOf(Color(0xFF213E36), Ink, Ink)))
                    .padding(inset).imePadding(), contentAlignment = Alignment.TopCenter
            ) {
                Box(Modifier.widthIn(max = 780.dp).fillMaxSize()) {
                    if (!state.paired) {
                        Pairing(state, send)
                    } else if (isHome) {
                        SearchPage(state, send, poster, searchScroll) { about = true }
                    } else {
                        LibraryPage(state, send)
                    }
                    if (state.loading) LinearProgressIndicator(Modifier.fillMaxWidth().align(Alignment.TopCenter))
                }
            }
        }
        if (state.paired && state.details != null) {
            MovieSheet(state, send, poster)
        }
        if (state.paired && state.preview != null) PreviewDialog(state, send)
        if (state.paired && state.removal != null) RemovalDialog(state, send)
        if (about && state.paired) AlertDialog(
            onDismissRequest = { about = false },
            title = { Text("Кинотеатр Печеневых", fontWeight = FontWeight.Bold) },
            text = {
                Column(Modifier.verticalScroll(rememberScrollState()), verticalArrangement = Arrangement.spacedBy(14.dp)) {
                    Text("Версия 2.1  ·  Android")
                    Text("Фильмы скачиваются на домашний SSD. На телевизоре откройте «Кинчики».")
                    Image(painterResource(R.drawable.tmdb_logo), "TMDB", Modifier.width(92.dp))
                    Text("This product uses the TMDB API but is not endorsed or certified by TMDB.", style = MaterialTheme.typography.bodySmall)
                }
            },
            dismissButton = { TextButton({ about = false; logout = true }) { Text("Выйти", color = Coral) } },
            confirmButton = { TextButton({ about = false }) { Text("Закрыть") } }
        )
        if (logout && state.paired) AlertDialog(
            onDismissRequest = { logout = false }, title = { Text("Выйти на этом устройстве?") },
            text = { Text("При следующем входе телефон нужно будет снова подключить к Giga.") },
            dismissButton = { TextButton({ logout = false }) { Text("Отмена") } },
            confirmButton = { TextButton({ logout = false; send("logout", emptyMap()) }) { Text("Выйти", color = Coral) } }
        )
    }
}

@Composable
private fun Hero(about: (() -> Unit)? = null) {
    val shape = RoundedCornerShape(26.dp)
    Box(
        Modifier.fillMaxWidth().clip(shape).background(Color(0xFF233B37))
            .border(1.dp, Sand.copy(alpha = 0.22f), shape)
    ) {
        Box(Modifier.matchParentSize()) {
            Image(
                painterResource(R.drawable.family_cat), null, Modifier.fillMaxWidth(0.61f).fillMaxHeight().align(Alignment.CenterEnd),
                alignment = BiasAlignment(0.1f, 0.36f), contentScale = ContentScale.Crop
            )
            Box(Modifier.matchParentSize().background(Brush.horizontalGradient(
                0f to Color(0xFF243E38), 0.395f to Color(0xFF243A38), 0.76f to Color.Transparent
            )))
            Canvas(Modifier.matchParentSize()) {
                listOf(.08f to .19f, .22f to .1f, .38f to .18f, .16f to .85f, .43f to .9f).forEach { (x,y) ->
                    drawCircle(Sand.copy(alpha = .46f), 1.dp.toPx(), Offset(size.width*x,size.height*y))
                }
            }
        }
        Column(Modifier.padding(horizontal = 20.dp, vertical = 34.dp).fillMaxWidth(.8f)) {
            Text("Кинотеатр", fontSize = 27.sp, lineHeight = 31.sp, fontWeight = FontWeight.ExtraBold, letterSpacing = (-.8).sp)
            Text("Печеневых", color = Sand, fontSize = 27.sp, lineHeight = 31.sp, fontWeight = FontWeight.ExtraBold, letterSpacing = (-.8).sp)
        }
        if (about != null) IconButton(about, modifier = Modifier.align(Alignment.TopEnd).padding(4.dp)) {
            Box(Modifier.size(30.dp).background(Ink.copy(alpha = .68f), CircleShape)
                .semantics { contentDescription = "О приложении" }, contentAlignment = Alignment.Center) {
                Text("i", color = Paper, fontWeight = FontWeight.Bold, fontSize = 16.sp)
            }
        }
    }
}

@Composable
private fun Pairing(state: CinemaState, send: Send) {
    Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(18.dp),
        verticalArrangement = Arrangement.spacedBy(18.dp)) {
        Hero()
        Spacer(Modifier.height(12.dp))
        Text("Домашний кинотеатр", style = MaterialTheme.typography.headlineSmall, fontWeight = FontWeight.Bold)
        if (state.code.isBlank()) {
            Text("Подключитесь к домашнему Wi-Fi и один раз подтвердите телефон на Giga.", color = Fog)
        } else {
            Text("Подтвердите этот код на Giga, затем проверьте подключение.", color = Fog)
            Surface(shape = RoundedCornerShape(20.dp), color = CardColor, modifier = Modifier.fillMaxWidth()) {
                Text(state.code.chunked(3).joinToString(" "), fontSize = 36.sp, fontWeight = FontWeight.Bold,
                    letterSpacing = 4.sp, color = Sand, modifier = Modifier.padding(22.dp))
            }
        }
        if (state.error.isNotBlank()) Text(state.error, color = Coral)
        if (state.loading) Text("Подключаемся к Giga…", color = Mint)
        else {
            Button(
                { send(if (state.code.isEmpty()) "family-pair-request" else "family-pair-claim", emptyMap()) },
                Modifier.fillMaxWidth().heightIn(min = 52.dp)
            ) { Text(if (state.code.isEmpty()) "Подключить устройство" else "Проверить подключение") }
            if (state.error.isNotBlank() || state.code.isNotBlank()) TextButton({ send("retry", emptyMap()) }) {
                Text("Проверить связь с Giga")
            }
        }
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun SearchPage(state: CinemaState, send: Send, poster: Poster, scroll: LazyGridState, about: () -> Unit) {
    val focus = LocalFocusManager.current
    var input by rememberSaveable(state.query) { mutableStateOf(state.query) }
    val items = if (state.searched) state.results.objects() else state.favorites.objects()
    val favorites = state.favorites.objects().map { it.identity() }.toSet()
    fun submit(text: String) {
        if (text.isBlank() || state.loading) return
        input = text.trim()
        focus.clearFocus()
        send("search", mapOf("q" to input))
    }
    LaunchedEffect(state.query, state.searched) { scroll.scrollToItem(0) }
    LazyVerticalGrid(
        columns = GridCells.Adaptive(135.dp), state = scroll,
        contentPadding = PaddingValues(start = 16.dp, end = 16.dp, top = 14.dp, bottom = 26.dp),
        verticalArrangement = Arrangement.spacedBy(16.dp), horizontalArrangement = Arrangement.spacedBy(12.dp),
        modifier = Modifier.fillMaxSize()
    ) {
        item(span = { GridItemSpan(maxLineSpan) }) { Hero(about) }
        item(span = { GridItemSpan(maxLineSpan) }) {
            TextField(
                value = input, onValueChange = { input = it.take(120) },
                singleLine = true, modifier = Modifier.fillMaxWidth(), shape = RoundedCornerShape(20.dp),
                placeholder = { Text("Фильм или сериал", maxLines = 1, overflow = TextOverflow.Ellipsis) },
                colors = TextFieldDefaults.colors(
                    focusedContainerColor = CardColor, unfocusedContainerColor = CardColor,
                    focusedIndicatorColor = Color.Transparent, unfocusedIndicatorColor = Color.Transparent
                ),
                keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
                keyboardActions = KeyboardActions(onSearch = { submit(input) }),
                trailingIcon = {
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        if (input.isNotEmpty() || state.searched) IconButton({
                            input = ""
                            if (state.searched) send("clearSearch", emptyMap())
                        }, enabled = !state.loading, modifier = Modifier.semantics { contentDescription = "Очистить поиск" }) {
                            Mark("close", Fog)
                        }
                        FilledIconButton(
                            { submit(input) }, enabled = input.isNotBlank() && !state.loading,
                            modifier = Modifier.padding(end = 4.dp).semantics { contentDescription = "Найти" }
                        ) { Mark("search", if (input.isBlank()) Fog else Ink) }
                    }
                }
            )
        }
        if (!state.searched && state.history.isNotEmpty()) item(span = { GridItemSpan(maxLineSpan) }) {
            Column {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Text("Недавние запросы", Modifier.weight(1f), color = Fog, fontWeight = FontWeight.SemiBold)
                    TextButton({ send("clearHistory", emptyMap()) }) { Text("Очистить") }
                }
                FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    state.history.take(6).forEach { query ->
                        SuggestionChip(onClick = { submit(query) }, label = {
                            Text(query, maxLines = 1, overflow = TextOverflow.Ellipsis)
                        }, shape = CircleShape)
                    }
                }
            }
        }
        item(span = { GridItemSpan(maxLineSpan) }) {
            Column(verticalArrangement = Arrangement.spacedBy(7.dp)) {
                if (state.loading && items.isEmpty()) Text("Ищем в каталоге…", color = Fog)
                else if (state.searched && items.isEmpty() && state.error.isBlank()) {
                    Text("Ничего не нашлось", style = MaterialTheme.typography.titleLarge)
                    Text("Проверьте название или попробуйте оригинальное.", color = Fog)
                } else if (!state.searched && items.isEmpty()) {
                    Text("Что посмотрим?", style = MaterialTheme.typography.headlineSmall, fontWeight = FontWeight.Bold)
                    Text("Найдите фильм и нажмите на закладку, чтобы сохранить его здесь.", color = Fog)
                } else if (items.isNotEmpty()) Text(
                    if (state.searched) "Нашли в каталоге" else "Избранное",
                    fontWeight = FontWeight.Bold, style = MaterialTheme.typography.titleLarge
                )
            }
        }
        items(items, key = { it.identity() }) { movie ->
            val favorite = movie.identity() in favorites
            Column(Modifier.clip(RoundedCornerShape(16.dp)).clickable(enabled = !state.loading) {
                focus.clearFocus()
                send("details", mapOf("media_type" to movie.s("type"), "media_id" to movie.s("id"),
                    "sort" to state.sort, "dir" to state.dir))
            }) {
                Box {
                    Artwork(movie, Modifier.fillMaxWidth(), poster)
                    IconButton(
                        { send("favorite", mapOf("id" to movie.s("id"), "type" to movie.s("type"))) },
                        Modifier.align(Alignment.TopEnd).semantics {
                            contentDescription = if (favorite) "Убрать из избранного" else "В избранное"
                        }
                    ) {
                        Box(Modifier.size(34.dp).background(Ink.copy(alpha = .82f), CircleShape), contentAlignment = Alignment.Center) {
                            Mark(if (favorite) "saved" else "save", if (favorite) Sand else Paper)
                        }
                    }
                    if (movie.s("rating").isNotBlank()) Surface(
                        color = Ink.copy(alpha = .9f), shape = RoundedCornerShape(9.dp),
                        modifier = Modifier.align(Alignment.BottomStart).padding(8.dp)
                    ) { Text("★ " + movie.s("rating"), Modifier.padding(horizontal = 8.dp, vertical = 4.dp),
                        color = Sand, fontSize = 12.sp, fontWeight = FontWeight.Bold) }
                }
                Text(movie.s("title"), Modifier.padding(top = 8.dp), maxLines = 2,
                    fontWeight = FontWeight.SemiBold, overflow = TextOverflow.Ellipsis)
                Text(movie.mediaLabel(), color = Fog, style = MaterialTheme.typography.bodySmall)
            }
        }
    }
}

@Composable
internal fun Artwork(item: JSONObject, modifier: Modifier, poster: Poster) {
    Box(modifier.aspectRatio(2f / 3).clip(RoundedCornerShape(16.dp))
        .background(Brush.linearGradient(listOf(Color(0xFF36504B), CardColor))),
        contentAlignment = Alignment.Center) {
        Text(item.s("title").take(1), fontWeight = FontWeight.ExtraBold, fontSize = 38.sp, color = Sand)
        if (item.s("poster").isNotBlank()) poster(item.s("poster"), Modifier.matchParentSize())
    }
}

@Composable
internal fun Mark(name: String, color: Color) {
    Canvas(Modifier.size(23.dp)) {
        val u = size.minDimension / 24f
        val stroke = Stroke(width = u * 1.9f, cap = StrokeCap.Round, join = StrokeJoin.Round)
        fun line(x1:Int, y1:Int, x2:Int, y2:Int) = drawLine(color, Offset(u*x1, u*y1), Offset(u*x2, u*y2), stroke.width, StrokeCap.Round)
        when(name) {
            "search" -> { drawCircle(color, u*7, Offset(u*10,u*10), style = stroke); line(15,15,21,21) }
            "close" -> { line(6,6,18,18); line(6,18,18,6) }
            "downloads" -> { line(12,3,12,16); line(6,10,12,16); line(12,16,18,10); line(4,21,20,21) }
            "files" -> drawPath(Path().apply {
                moveTo(u*2,u*5); lineTo(u*9,u*5); lineTo(u*11,u*8); lineTo(u*22,u*8)
                lineTo(u*22,u*19); lineTo(u*2,u*19); close()
            }, color, style = stroke)
            else -> drawPath(Path().apply {
                moveTo(u*6,u*3); lineTo(u*18,u*3); lineTo(u*18,u*21); lineTo(u*12,u*16); lineTo(u*6,u*21); close()
            }, color, style = if (name == "saved") androidx.compose.ui.graphics.drawscope.Fill else stroke)
        }
    }
}
