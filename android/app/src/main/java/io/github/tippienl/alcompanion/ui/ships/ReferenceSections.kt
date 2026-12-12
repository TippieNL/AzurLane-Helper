package io.github.tippienl.alcompanion.ui.ships

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import io.github.tippienl.alcompanion.data.api.ReferenceShip
import io.github.tippienl.alcompanion.data.api.Ship
import io.github.tippienl.alcompanion.ui.common.SectionCard
import io.github.tippienl.alcompanion.ui.common.SingleChoiceChips
import io.github.tippienl.alcompanion.ui.theme.StatValueStyle
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.doubleOrNull
import java.util.Locale

// Renders the community reference data (Lycoris-AzurAPI). Its shapes vary
// between ships, so everything here is defensive: unknown or missing parts
// are skipped instead of failing the screen.

private val STAT_LABELS = linkedMapOf(
    "health" to "HP",
    "firepower" to "FP",
    "torpedo" to "TRP",
    "aviation" to "AVI",
    // The upstream data spells anti-air "antiwar".
    "antiwar" to "AA",
    "antiair" to "AA",
    "reload" to "RLD",
    "evasion" to "EVA",
    "accuracy" to "ACC",
    "speed" to "SPD",
    "luck" to "LCK",
    "antisubmarineWarfare" to "ASW",
    "antisubmarine" to "ASW",
    "oxygen" to "OXY",
    "ammunition" to "AMMO",
    "huntingRange" to "Hunting range",
    "armor" to "Armor",
    "oilConsumption" to "Oil cost",
)

private val STAT_SETS = linkedMapOf(
    "level100" to "Lv 100",
    "level120" to "Lv 120",
    "level125" to "Lv 125",
    "level100Retrofit" to "Lv 100 Retrofit",
    "level120Retrofit" to "Lv 120 Retrofit",
    "level125Retrofit" to "Lv 125 Retrofit",
)

private fun JsonElement?.asObject(): JsonObject? = this as? JsonObject
private fun JsonElement?.asArray(): JsonArray? = this as? JsonArray

/** Plain text for a JSON value ("12", "Light", "a, b"). */
fun JsonElement?.displayText(): String = when (this) {
    null, JsonNull -> ""
    is JsonPrimitive -> {
        val number = doubleOrNull
        when {
            isString -> content
            number != null && number % 1.0 == 0.0 -> number.toLong().toString()
            number != null -> String.format(Locale.getDefault(), "%.2f", number).trimEnd('0').trimEnd('.', ',')
            else -> content
        }
    }
    is JsonArray -> joinToString(", ") { it.displayText() }
    is JsonObject -> entries.joinToString(", ") { (k, v) -> "$k: ${v.displayText()}" }
}

private fun statLabel(key: String): String = STAT_LABELS[key]
    ?: key.replace(Regex("([a-z])([A-Z])"), "$1 $2").replaceFirstChar { it.uppercase() }

@OptIn(ExperimentalLayoutApi::class)
@Composable
fun ReferenceStatsCard(ship: Ship, reference: ReferenceShip) {
    val stats = reference.stats.asObject() ?: return
    val sets = STAT_SETS.keys.filter { stats[it] is JsonObject }
    if (sets.isEmpty()) return
    val default = when {
        ship.retrofitted && ship.level >= 120 && "level120Retrofit" in sets -> "level120Retrofit"
        ship.retrofitted && "level100Retrofit" in sets -> "level100Retrofit"
        ship.level >= 120 && "level120" in sets -> "level120"
        else -> sets.first()
    }
    var selected by remember(ship.id) { mutableStateOf(default) }
    SectionCard(title = "Base stats") {
        SingleChoiceChips(sets, selected, { selected = it }, label = { STAT_SETS[it] ?: it })
        val values = stats[selected].asObject() ?: return@SectionCard
        FlowRow(horizontalArrangement = Arrangement.spacedBy(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            // Known stats first in game order, then anything else the data has.
            val ordered = STAT_LABELS.keys.filter { it in values } + values.keys.filterNot { it in STAT_LABELS }
            ordered.distinctBy { STAT_LABELS[it] ?: it }.forEach { key ->
                Column(Modifier.width(72.dp)) {
                    Text(statLabel(key), style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    Text(values[key].displayText(), style = StatValueStyle)
                }
            }
        }
        Text(
            "Base values without equipment, from community reference data.",
            style = MaterialTheme.typography.bodySmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
    }
}

@Composable
fun ReferenceSlotsCard(reference: ReferenceShip) {
    val slots = reference.slots.asArray()?.mapNotNull { it.asObject() }.orEmpty()
    if (slots.isEmpty()) return
    SectionCard(title = "Equipment efficiency") {
        slots.forEachIndexed { index, slot ->
            val type = slot["type"].displayText()
            val min = (slot["minEfficiency"] as? JsonPrimitive)?.doubleOrNull
            val max = (slot["maxEfficiency"] as? JsonPrimitive)?.doubleOrNull
            Row {
                Text("${index + 1}. $type", Modifier.weight(1f))
                if (min != null) {
                    Text(
                        if (max != null && max != min) "${percent(min)} → ${percent(max)}" else percent(min),
                        fontWeight = FontWeight.SemiBold,
                    )
                }
            }
        }
    }
}

private fun percent(value: Double) = "${(value * 100).toInt()}%"

@Composable
fun ReferenceSkillsCard(reference: ReferenceShip) {
    val skills = reference.skills.asArray()?.mapNotNull { it.asObject() }.orEmpty()
    if (skills.isEmpty()) return
    SectionCard(title = "Skills") {
        skills.forEach { skill ->
            val name = skill["names"].asObject()?.get("en").displayText().ifBlank { skill["name"].displayText() }
            val color = when (skill["color"].displayText().lowercase()) {
                "red" -> Color(0xFFFF6B6B)
                "blue" -> Color(0xFF5CC8F2)
                "yellow", "gold" -> Color(0xFFFFC83D)
                else -> MaterialTheme.colorScheme.onSurfaceVariant
            }
            Column(Modifier.padding(bottom = 4.dp)) {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Spacer(Modifier.size(10.dp).background(color, CircleShape))
                    Text(name, fontWeight = FontWeight.SemiBold, modifier = Modifier.padding(start = 8.dp))
                }
                Text(skill["description"].displayText(), style = MaterialTheme.typography.bodySmall)
            }
        }
    }
}

@Composable
fun ReferenceLimitBreaksCard(reference: ReferenceShip) {
    val breaks = reference.limitBreaks.asArray().orEmpty()
    if (breaks.isEmpty()) return
    SectionCard(title = "Limit breaks") {
        breaks.forEachIndexed { index, entry ->
            Row {
                Text("${index + 1}", Modifier.width(24.dp), fontWeight = FontWeight.Bold, color = MaterialTheme.colorScheme.primary)
                Text(entry.displayText(), style = MaterialTheme.typography.bodySmall)
            }
        }
    }
}

@Composable
fun ReferenceInfoCard(reference: ReferenceShip) {
    val obtained = reference.obtainedFrom.asObject()?.let { obj ->
        obj["obtainedFrom"].displayText().ifBlank { obj.displayText() }
    } ?: reference.obtainedFrom.displayText()
    SectionCard(title = "Reference") {
        reference.shipClass?.let { InfoLine("Class", it) }
        reference.names?.code?.let { InfoLine("Code name", it) }
        reference.names?.jp?.let { InfoLine("Japanese", it) }
        reference.names?.cn?.let { InfoLine("Chinese", it) }
        InfoLine("Retrofit", if (reference.hasRetrofit) "Available" else "None")
        if (obtained.isNotBlank()) InfoLine("Obtained from", obtained)
        reference.dataVersion?.let { InfoLine("Data version", it.take(10)) }
    }
}

@Composable
private fun InfoLine(label: String, value: String) {
    Column {
        Text(label, style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        Text(value, style = MaterialTheme.typography.bodyMedium)
    }
}
