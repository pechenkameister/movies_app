package ru.pechenev.familymovies

import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.activity.result.contract.ActivityResultContracts
import androidx.activity.viewModels
import androidx.compose.foundation.layout.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import coil.compose.AsyncImage
import org.json.JSONArray

private const val LOCAL_NETWORK = "android.permission.ACCESS_LOCAL_NETWORK"

class MainActivity : ComponentActivity() {
    private val model by viewModels<CinemaModel> {
        object : ViewModelProvider.Factory {
            override fun <T : ViewModel> create(modelClass: Class<T>): T {
                val prefs = applicationContext.getSharedPreferences("library", MODE_PRIVATE)
                val library = object : Library {
                    override fun read(key: String) = runCatching {
                        JSONArray(prefs.getString(key, "[]") ?: "[]")
                    }.getOrElse { JSONArray() }
                    override fun write(key: String, value: JSONArray) {
                        prefs.edit().putString(key, value.toString()).apply()
                    }
                }
                @Suppress("UNCHECKED_CAST")
                return CinemaModel(Router(DeviceVault(applicationContext), routerClient(applicationContext)), library) as T
            }
        }
    }
    private var allowed by mutableStateOf(false)
    private val permission = registerForActivityResult(ActivityResultContracts.RequestPermission()) { granted ->
        allowed = granted
        if (granted && lifecycle.currentState.isAtLeast(androidx.lifecycle.Lifecycle.State.RESUMED)) model.foreground(true)
    }
    private fun permitted() = Build.VERSION.SDK_INT < 37 ||
        checkSelfPermission(LOCAL_NETWORK) == PackageManager.PERMISSION_GRANTED

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        enableEdgeToEdge()
        allowed = permitted()
        setContent {
            if (allowed) {
                val screen by model.state.collectAsStateWithLifecycle()
                CinemaApp(screen, model::send) { url, layout ->
                    if (posterUrl.matches(url)) AsyncImage(
                        model = url, contentDescription = null, modifier = layout, contentScale = ContentScale.Crop
                    )
                }
            } else MaterialTheme(colorScheme = darkColorScheme(primary = Mint, surface = Ink, onSurface = Paper)) {
                Surface(Modifier.fillMaxSize()) {
                    Column(Modifier.safeDrawingPadding().padding(28.dp),
                        verticalArrangement = Arrangement.spacedBy(16.dp, Alignment.CenterVertically)) {
                        Text("Доступ к домашней сети", style = MaterialTheme.typography.headlineSmall)
                        Text("Разрешите подключение к Giga, чтобы искать фильмы и управлять загрузками.")
                        Button({ permission.launch(LOCAL_NETWORK) }) { Text("Разрешить доступ") }
                        TextButton({ startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS,
                            Uri.parse("package:$packageName"))) }) { Text("Открыть настройки") }
                    }
                }
            }
        }
    }

    override fun onResume() {
        super.onResume()
        allowed = permitted()
        if (allowed) model.foreground(true)
    }

    override fun onPause() {
        if (allowed) model.foreground(false)
        super.onPause()
    }
}
