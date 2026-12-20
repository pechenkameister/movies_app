package ru.pechenev.familymovies

import android.graphics.Bitmap
import androidx.compose.runtime.mutableStateOf
import android.graphics.Canvas
import androidx.activity.ComponentActivity
import androidx.compose.ui.test.*
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.*
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import java.io.File

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [35], qualifiers = "w393dp-h852dp-xhdpi")
@GraphicsMode(GraphicsMode.Mode.NATIVE)
class CinemaUiTest {
    @get:Rule val compose = createAndroidComposeRule<ComponentActivity>()

    private fun capture(name: String) {
        compose.waitForIdle()
        compose.runOnIdle {
            val root = compose.activity.window.decorView
            val bitmap = Bitmap.createBitmap(root.width,root.height,Bitmap.Config.ARGB_8888)
            root.draw(Canvas(bitmap))
            val out = File("build/reports/cinema/$name.png")
            out.parentFile?.mkdirs()
            out.outputStream().use { check(bitmap.compress(Bitmap.CompressFormat.PNG,100,it)) }
        }
    }

    @Test fun searchSelectAndRemove() {
        val actions = mutableListOf<String>()
        val movie = JSONObject("""{"type":"tv","id":"7","year":"2025","title":"Лето","rating":"8,4","synopsis":"Путешествие к морю."}""")
        val response = JSONObject("""{"releases":[{"id":"release","size":5432554432,"seeds":84,"tracker":"test","quality":"4K","title":"Лето. Сезон 1"}]}""").put("item", movie)
        val state = mutableStateOf(CinemaState(loading = false, paired = true))
        compose.setContent {
            CinemaApp(state.value, { action, _ -> actions.add(action) }) { _,_ -> }
        }
        compose.onNodeWithText("Фильм или сериал").assertExists()
        capture("home")
        compose.onNode(hasSetTextAction()).performTextInput("Лето")
        compose.onNodeWithContentDescription("Найти").performClick()
        compose.runOnIdle {
            assertEquals(listOf("search"),actions)
            state.value = state.value.copy(query = "Лето", searched = true, results = JSONArray().put(movie))
        }
        compose.onNodeWithText("Сериал  ·  2025").performClick()
        compose.runOnIdle {
            assertEquals("details", actions.last())
            state.value = state.value.copy(details = response)
        }
        compose.onNodeWithText("Выбрать").performScrollTo().performClick()
        compose.onNodeWithText("Отмена").performClick()
        compose.runOnIdle {
            assertFalse(actions.contains("catalog-download"))
            state.value = state.value.copy(details = null, tab = "downloads", downloads = JSONArray(
                """[{"id":"job","name":"Лето. Сезон 1","state":"active","label":"Скачивается","progress":42.6,"percent":"42,6%","speed":"4,1 МБ/с","left":"2,8 ГБ","size":"4,9 ГБ","eta":"12 мин","canDelete":true}]"""))
        }
        compose.onNodeWithText("42,6%").assertIsDisplayed()
        capture("downloads")
        compose.onNodeWithText("Удалить загрузку").performClick()
        compose.runOnIdle {
            assertEquals("prepare-removal", actions.last())
            state.value = state.value.copy(removal = JSONObject("""{"kind":"torrent-data","name":"Лето","ticket":"ticket"}"""))
        }
        compose.onNodeWithText("Отмена").performClick()
        compose.runOnIdle {
            assertEquals("dismissRemoval",actions.last())
            assertFalse(actions.contains("confirm-removal"))
        }
    }
}
