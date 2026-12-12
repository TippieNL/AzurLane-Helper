package io.github.tippienl.alcompanion.ui.navigation

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.consumeWindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.automirrored.filled.List
import androidx.compose.material.icons.filled.AddCircle
import androidx.compose.material.icons.filled.Build
import androidx.compose.material.icons.filled.Home
import androidx.compose.material.icons.filled.Settings
import androidx.compose.material.icons.filled.Star
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.NavigationBar
import androidx.compose.material3.NavigationBarItem
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.TopAppBarDefaults
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.text.style.TextOverflow
import androidx.navigation.NavDestination
import androidx.navigation.NavDestination.Companion.hasRoute
import androidx.navigation.NavDestination.Companion.hierarchy
import androidx.navigation.NavGraph.Companion.findStartDestination
import androidx.navigation.compose.NavHost
import androidx.navigation.compose.composable
import androidx.navigation.compose.currentBackStackEntryAsState
import androidx.navigation.compose.rememberNavController
import androidx.navigation.toRoute
import io.github.tippienl.alcompanion.ui.dashboard.DashboardScreen
import io.github.tippienl.alcompanion.ui.equipment.EquipmentEditScreen
import io.github.tippienl.alcompanion.ui.equipment.EquipmentListScreen
import io.github.tippienl.alcompanion.ui.fleets.FleetDetailScreen
import io.github.tippienl.alcompanion.ui.fleets.FleetEditScreen
import io.github.tippienl.alcompanion.ui.fleets.FleetListScreen
import io.github.tippienl.alcompanion.ui.importer.ImportScreen
import io.github.tippienl.alcompanion.ui.settings.SettingsScreen
import io.github.tippienl.alcompanion.ui.ships.ShipDetailScreen
import io.github.tippienl.alcompanion.ui.ships.ShipEditScreen
import io.github.tippienl.alcompanion.ui.ships.ShipListScreen
import kotlinx.serialization.Serializable

// Type-safe routes. An id of 0 on an edit route means "create new".
@Serializable object DashboardRoute
@Serializable object ShipsRoute
@Serializable data class ShipDetailRoute(val id: Long)
@Serializable data class ShipEditRoute(val id: Long = 0)
@Serializable object EquipmentRoute
@Serializable data class EquipmentEditRoute(val id: Long = 0)
@Serializable object FleetsRoute
@Serializable data class FleetDetailRoute(val id: Long)
@Serializable data class FleetEditRoute(val id: Long = 0)
@Serializable object ImportRoute
@Serializable object SettingsRoute

private data class TopLevel(val label: String, val icon: ImageVector, val route: Any)

private val topLevel = listOf(
    TopLevel("Dashboard", Icons.Filled.Home, DashboardRoute),
    TopLevel("Ships", Icons.Filled.Star, ShipsRoute),
    TopLevel("Equipment", Icons.Filled.Build, EquipmentRoute),
    TopLevel("Fleets", Icons.AutoMirrored.Filled.List, FleetsRoute),
    TopLevel("Import", Icons.Filled.AddCircle, ImportRoute),
    TopLevel("Settings", Icons.Filled.Settings, SettingsRoute),
)

/** True when this destination (or a parent graph) is [route]. */
private fun NavDestination?.isIn(route: Any): Boolean = this?.hierarchy?.any { it.hasRoute(route::class) } == true

@Composable
fun AppRoot() {
    val nav = rememberNavController()
    val backStack by nav.currentBackStackEntryAsState()
    val destination = backStack?.destination
    val showBottomBar = topLevel.any { destination.isIn(it.route) }

    Scaffold(
        bottomBar = {
            if (showBottomBar) {
                NavigationBar {
                    topLevel.forEach { item ->
                        val selected = destination.isIn(item.route)
                        NavigationBarItem(
                            selected = selected,
                            alwaysShowLabel = false,
                            onClick = {
                                nav.navigate(item.route) {
                                    popUpTo(nav.graph.findStartDestination().id) { saveState = true }
                                    launchSingleTop = true
                                    restoreState = true
                                }
                            },
                            icon = { Icon(item.icon, contentDescription = item.label) },
                            label = { Text(item.label, maxLines = 1, overflow = TextOverflow.Ellipsis) },
                        )
                    }
                }
            }
        },
    ) { padding ->
        // Only the bottom inset is applied here; each screen's top bar handles the status bar.
        Box(Modifier.fillMaxSize().padding(bottom = padding.calculateBottomPadding()).consumeWindowInsets(padding)) {
            NavHost(navController = nav, startDestination = DashboardRoute) {
                composable<DashboardRoute> {
                    DashboardScreen(
                        onOpenSettings = { nav.navigate(SettingsRoute) { launchSingleTop = true } },
                        onOpenImport = { nav.navigate(ImportRoute) { launchSingleTop = true } },
                    )
                }
                composable<ShipsRoute> {
                    ShipListScreen(
                        onOpenShip = { nav.navigate(ShipDetailRoute(it)) },
                        onAddShip = { nav.navigate(ShipEditRoute()) },
                    )
                }
                composable<ShipDetailRoute> { entry ->
                    val id = entry.toRoute<ShipDetailRoute>().id
                    ShipDetailScreen(
                        shipId = id,
                        onBack = { nav.popBackStack() },
                        onEdit = { nav.navigate(ShipEditRoute(id)) },
                        onOpenFleet = { nav.navigate(FleetDetailRoute(it)) },
                    )
                }
                composable<ShipEditRoute> { entry ->
                    ShipEditScreen(
                        shipId = entry.toRoute<ShipEditRoute>().id,
                        onDone = { nav.popBackStack() },
                        onDeleted = { nav.popBackStack(ShipsRoute, inclusive = false) },
                    )
                }
                composable<EquipmentRoute> {
                    EquipmentListScreen(
                        onOpen = { nav.navigate(EquipmentEditRoute(it)) },
                        onAdd = { nav.navigate(EquipmentEditRoute()) },
                    )
                }
                composable<EquipmentEditRoute> { entry ->
                    EquipmentEditScreen(
                        equipmentId = entry.toRoute<EquipmentEditRoute>().id,
                        onDone = { nav.popBackStack() },
                        onOpenShip = { nav.navigate(ShipDetailRoute(it)) },
                    )
                }
                composable<FleetsRoute> {
                    FleetListScreen(
                        onOpen = { nav.navigate(FleetDetailRoute(it)) },
                        onAdd = { nav.navigate(FleetEditRoute()) },
                    )
                }
                composable<FleetDetailRoute> { entry ->
                    val id = entry.toRoute<FleetDetailRoute>().id
                    FleetDetailScreen(
                        fleetId = id,
                        onBack = { nav.popBackStack() },
                        onEdit = { nav.navigate(FleetEditRoute(id)) },
                        onOpenShip = { nav.navigate(ShipDetailRoute(it)) },
                    )
                }
                composable<FleetEditRoute> { entry ->
                    FleetEditScreen(
                        fleetId = entry.toRoute<FleetEditRoute>().id,
                        onDone = { nav.popBackStack() },
                        onDeleted = { nav.popBackStack(FleetsRoute, inclusive = false) },
                    )
                }
                composable<ImportRoute> { ImportScreen() }
                composable<SettingsRoute> { SettingsScreen() }
            }
        }
    }
}

/**
 * Standard screen frame: top app bar (with optional back button and actions),
 * snackbar host and floating action button.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun AppScaffold(
    title: String,
    onBack: (() -> Unit)? = null,
    snackbar: SnackbarHostState = remember { SnackbarHostState() },
    actions: @Composable () -> Unit = {},
    floatingActionButton: @Composable () -> Unit = {},
    content: @Composable (Modifier) -> Unit,
) {
    Scaffold(
        topBar = {
            TopAppBar(
                title = { Text(title, maxLines = 1, overflow = TextOverflow.Ellipsis) },
                navigationIcon = {
                    if (onBack != null) {
                        IconButton(onClick = onBack) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = "Back") }
                    }
                },
                actions = { actions() },
                colors = TopAppBarDefaults.topAppBarColors(containerColor = MaterialTheme.colorScheme.surface),
            )
        },
        snackbarHost = { SnackbarHost(snackbar) },
        floatingActionButton = floatingActionButton,
        contentWindowInsets = WindowInsets(0),
    ) { padding ->
        content(Modifier.padding(padding).consumeWindowInsets(padding))
    }
}
