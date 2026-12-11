package io.github.tippienl.alcompanion.ui.common

import io.github.tippienl.alcompanion.data.api.ApiException
import java.time.Instant
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.time.format.FormatStyle
import java.util.Locale

/** Loading state of a screen or section. */
sealed interface LoadState<out T> {
    data object Loading : LoadState<Nothing>
    data class Error(val message: String, val details: List<String> = emptyList()) : LoadState<Nothing>
    data class Ready<T>(val value: T) : LoadState<T>
}

/** A user-facing message for any failure, with hints for the common cases. */
fun Throwable.userMessage(): String = when (this) {
    is ApiException.Http -> when {
        status == 401 -> "The backend rejected the API token ($message). Check the token in Settings."
        code == "insufficient_scope" -> "This token is not allowed to do that ($message). Use a token with a higher scope."
        code == "rate_limited" -> "Too many requests. Wait a minute and try again."
        code == "https_required" -> "The backend requires HTTPS for this connection."
        else -> message ?: "HTTP $status"
    }
    is ApiException -> message ?: javaClass.simpleName
    else -> message ?: javaClass.simpleName
}

/** Field-level validation messages, if the failure carried any. */
fun Throwable.userDetails(): List<String> = (this as? ApiException.Http)?.details.orEmpty()

fun Throwable.toErrorState(): LoadState.Error = LoadState.Error(userMessage(), userDetails())

/** "double_line" -> "Double line", "operation_siren" -> "Operation siren". */
fun humanize(value: String): String =
    value.replace('_', ' ').replaceFirstChar { if (it.isLowerCase()) it.titlecase(Locale.getDefault()) else it.toString() }

private val dateTimeFormat: DateTimeFormatter =
    DateTimeFormatter.ofLocalizedDateTime(FormatStyle.MEDIUM, FormatStyle.SHORT).withZone(ZoneId.systemDefault())

/** Formats an API timestamp (UTC ISO-8601) in the phone's time zone. */
fun formatTimestamp(iso: String?): String {
    if (iso.isNullOrBlank()) return "never"
    return runCatching { dateTimeFormat.format(Instant.parse(iso)) }.getOrDefault(iso)
}

fun formatMillis(millis: Long): String =
    if (millis <= 0L) "never" else dateTimeFormat.format(Instant.ofEpochMilli(millis))

fun formatBytes(bytes: Long?): String {
    if (bytes == null) return "?"
    val units = listOf("B", "KB", "MB", "GB")
    var value = bytes.toDouble()
    var unit = 0
    while (value >= 1024 && unit < units.lastIndex) {
        value /= 1024
        unit++
    }
    return if (unit == 0) "$bytes B" else String.format(Locale.getDefault(), "%.1f %s", value, units[unit])
}
