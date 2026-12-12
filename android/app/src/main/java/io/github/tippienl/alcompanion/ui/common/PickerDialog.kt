package io.github.tippienl.alcompanion.ui.common

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.delay

/**
 * Dialog that searches the backend and lets the user pick one item.
 * [chips] (optional) is a single-choice filter; null selection means "all".
 * [fetch] runs again (debounced) whenever the search text or chip changes.
 */
@Composable
fun <T> PickerDialog(
    title: String,
    onDismiss: () -> Unit,
    onPick: (T) -> Unit,
    fetch: suspend (search: String, chip: String?) -> List<T>,
    itemKey: (T) -> Any,
    itemContent: @Composable (T) -> Unit,
    chips: List<String> = emptyList(),
    initialChip: String? = null,
    extraAction: (@Composable () -> Unit)? = null,
) {
    var search by remember { mutableStateOf("") }
    var chip by remember { mutableStateOf(initialChip) }
    var state by remember { mutableStateOf<LoadState<List<T>>>(LoadState.Loading) }

    LaunchedEffect(search, chip) {
        state = LoadState.Loading
        delay(250)
        state = try {
            LoadState.Ready(fetch(search, chip))
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            e.toErrorState()
        }
    }

    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(title) },
        text = {
            Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                SearchField(search, { search = it }, "Search")
                if (chips.isNotEmpty()) {
                    SingleChoiceChips(listOf("all") + chips, chip ?: "all", { chip = if (it == "all") null else it })
                }
                Box(Modifier.fillMaxWidth().heightIn(min = 120.dp, max = 380.dp), contentAlignment = Alignment.Center) {
                    when (val s = state) {
                        LoadState.Loading -> CircularProgressIndicator()
                        is LoadState.Error -> Text(s.message, color = MaterialTheme.colorScheme.error)
                        is LoadState.Ready -> if (s.value.isEmpty()) {
                            Text("Nothing found", color = MaterialTheme.colorScheme.onSurfaceVariant)
                        } else {
                            LazyColumn(Modifier.fillMaxWidth()) {
                                items(s.value, key = itemKey) { item ->
                                    Box(Modifier.fillMaxWidth().clickable { onPick(item) }.padding(vertical = 8.dp)) {
                                        itemContent(item)
                                    }
                                    HorizontalDivider()
                                }
                            }
                        }
                    }
                }
            }
        },
        confirmButton = { extraAction?.invoke() },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Close") } },
    )
}
