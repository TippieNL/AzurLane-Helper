package io.github.tippienl.alcompanion

import android.os.Bundle
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import io.github.tippienl.alcompanion.ui.navigation.AppRoot
import io.github.tippienl.alcompanion.ui.theme.AlcTheme

class MainActivity : ComponentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        enableEdgeToEdge()
        super.onCreate(savedInstanceState)
        setContent {
            AlcTheme {
                AppRoot()
            }
        }
    }
}
