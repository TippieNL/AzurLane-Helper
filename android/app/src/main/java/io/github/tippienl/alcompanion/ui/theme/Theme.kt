package io.github.tippienl.alcompanion.ui.theme

import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Typography
import androidx.compose.material3.darkColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.sp

// Dark naval palette: deep navy surfaces, gold accent, cyan secondary.
private val Navy950 = Color(0xFF070B16)
private val Navy900 = Color(0xFF0B1222)
private val Navy800 = Color(0xFF131C33)
private val Navy700 = Color(0xFF1C2845)
private val Gold = Color(0xFFE8B64C)
private val GoldDark = Color(0xFF3D2E0B)
private val Cyan = Color(0xFF5CC8F2)
private val CyanDark = Color(0xFF0B3446)

private val Scheme = darkColorScheme(
    primary = Gold,
    onPrimary = Color(0xFF241A00),
    primaryContainer = GoldDark,
    onPrimaryContainer = Color(0xFFFFE3A3),
    secondary = Cyan,
    onSecondary = Color(0xFF00212E),
    secondaryContainer = CyanDark,
    onSecondaryContainer = Color(0xFFBDE9FF),
    tertiary = Color(0xFFB39DFF),
    background = Navy950,
    onBackground = Color(0xFFE3E7F2),
    surface = Navy900,
    onSurface = Color(0xFFE3E7F2),
    surfaceVariant = Navy800,
    onSurfaceVariant = Color(0xFFA9B3CC),
    surfaceContainerLowest = Navy950,
    surfaceContainerLow = Navy900,
    surfaceContainer = Navy800,
    surfaceContainerHigh = Navy700,
    surfaceContainerHighest = Color(0xFF243256),
    outline = Color(0xFF3B4A6E),
    outlineVariant = Color(0xFF26324F),
    error = Color(0xFFFF6B6B),
    onError = Color(0xFF3A0000),
    errorContainer = Color(0xFF4A1414),
    onErrorContainer = Color(0xFFFFDAD6),
)

private val AppTypography = Typography().run {
    copy(
        titleLarge = titleLarge.copy(fontWeight = FontWeight.Bold, letterSpacing = 0.5.sp),
        titleMedium = titleMedium.copy(fontWeight = FontWeight.SemiBold),
        labelLarge = labelLarge.copy(fontWeight = FontWeight.SemiBold, letterSpacing = 0.4.sp),
        headlineMedium = headlineMedium.copy(fontWeight = FontWeight.Bold),
    )
}

@Composable
fun AlcTheme(content: @Composable () -> Unit) {
    MaterialTheme(colorScheme = Scheme, typography = AppTypography, content = content)
}

/** In-game rarity colours. */
object RarityColors {
    val Normal = Color(0xFFB0BEC5)
    val Rare = Color(0xFF4FA3FF)
    val Elite = Color(0xFFB66DFF)
    val SuperRare = Color(0xFFFFC83D)
    val UltraRare = Color(0xFFFF7AC8)

    fun of(rarity: String): Color = when (rarity.lowercase()) {
        "normal" -> Normal
        "rare" -> Rare
        "elite" -> Elite
        "super rare", "priority" -> SuperRare
        "ultra rare", "decisive" -> UltraRare
        else -> Normal
    }
}

/** Numbers in stat grids. */
val StatValueStyle = TextStyle(fontWeight = FontWeight.Bold, fontSize = 18.sp)
