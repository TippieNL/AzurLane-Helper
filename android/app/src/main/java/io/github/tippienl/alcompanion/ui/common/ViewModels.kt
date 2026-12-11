package io.github.tippienl.alcompanion.ui.common

import androidx.compose.runtime.Composable
import androidx.compose.ui.platform.LocalContext
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewmodel.compose.viewModel
import androidx.lifecycle.viewmodel.initializer
import androidx.lifecycle.viewmodel.viewModelFactory
import io.github.tippienl.alcompanion.AppContainer
import io.github.tippienl.alcompanion.appContainer

/**
 * Creates (or reuses) a ViewModel scoped to the current navigation entry,
 * built from the app's [AppContainer]. [key] separates instances, e.g. per ship id.
 */
@Composable
inline fun <reified VM : ViewModel> appViewModel(key: String? = null, crossinline create: (AppContainer) -> VM): VM {
    val container = LocalContext.current.appContainer
    return viewModel(key = key, factory = viewModelFactory { initializer { create(container) } })
}
