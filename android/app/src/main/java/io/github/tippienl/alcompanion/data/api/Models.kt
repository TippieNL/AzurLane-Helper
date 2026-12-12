package io.github.tippienl.alcompanion.data.api

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject

// These classes mirror the REST API's JSON (docs/api.md) field by field.
// Unknown fields are ignored, so newer backends stay compatible.

@Serializable
data class Pagination(
    val page: Int = 1,
    @SerialName("per_page") val perPage: Int = 50,
    val total: Int = 0,
    @SerialName("total_pages") val totalPages: Int = 0,
)

data class Page<T>(val items: List<T>, val pagination: Pagination)

// ----------------------------------------------------------------- Health

@Serializable
data class Health(
    val status: String,
    val service: String? = null,
    val version: String? = null,
    val time: String? = null,
    val database: HealthDatabase? = null,
)

@Serializable
data class HealthDatabase(
    val status: String,
    @SerialName("latency_ms") val latencyMs: Int? = null,
    @SerialName("schema_version") val schemaVersion: Int? = null,
)

// ------------------------------------------------------------------ Ships

@Serializable
data class Ship(
    val id: Long,
    @SerialName("game_id") val gameId: Long? = null,
    val name: String,
    val rarity: String,
    val faction: String,
    @SerialName("ship_type") val shipType: String,
    val level: Int = 1,
    val experience: Long = 0,
    val stars: Int = 1,
    @SerialName("limit_break") val limitBreak: Int = 0,
    val retrofitted: Boolean = false,
    @SerialName("retrofit_available") val retrofitAvailable: Boolean? = null,
    val affinity: Int = 0,
    val oathed: Boolean = false,
    val owned: Boolean = true,
    val notes: String? = null,
    val source: String = "manual",
    @SerialName("ocr_confidence") val ocrConfidence: Double? = null,
    @SerialName("thumbnail_url") val thumbnailUrl: String? = null,
    @SerialName("created_at") val createdAt: String? = null,
    @SerialName("updated_at") val updatedAt: String? = null,
    // Detail view only:
    val equipment: List<LoadoutSlot>? = null,
    val fleets: List<ShipFleetRef>? = null,
    val reference: ReferenceShip? = null,
)

@Serializable
data class LoadoutSlot(
    val slot: Int,
    @SerialName("equipment_id") val equipmentId: Long,
    @SerialName("game_id") val gameId: Long? = null,
    val name: String,
    val category: String = "other",
    val type: String = "",
    val rarity: String = "",
    @SerialName("enhancement_level") val enhancementLevel: Int = 0,
)

@Serializable
data class ShipFleetRef(
    @SerialName("fleet_id") val fleetId: Long,
    val name: String,
    val position: String,
    val slot: Int,
)

// -------------------------------------------------------------- Reference

@Serializable
data class ReferenceShip(
    @SerialName("game_id") val gameId: Long,
    val name: String,
    val names: ReferenceNames? = null,
    val rarity: String? = null,
    val stars: Int? = null,
    @SerialName("class") val shipClass: String? = null,
    @SerialName("ship_type") val shipType: String? = null,
    @SerialName("retrofit_ship_type") val retrofitShipType: String? = null,
    val faction: String? = null,
    @SerialName("has_retrofit") val hasRetrofit: Boolean = false,
    @SerialName("thumbnail_url") val thumbnailUrl: String? = null,
    @SerialName("wiki_url") val wikiUrl: String? = null,
    // Raw community data; shapes vary per ship, so they stay JSON.
    val stats: JsonElement? = null,
    val slots: JsonElement? = null,
    val skills: JsonElement? = null,
    @SerialName("limit_breaks") val limitBreaks: JsonElement? = null,
    @SerialName("obtained_from") val obtainedFrom: JsonElement? = null,
    @SerialName("data_version") val dataVersion: String? = null,
)

@Serializable
data class ReferenceNames(
    val en: String? = null,
    val jp: String? = null,
    val cn: String? = null,
    val code: String? = null,
)

// -------------------------------------------------------------- Equipment

@Serializable
data class Equipment(
    val id: Long,
    @SerialName("game_id") val gameId: Long? = null,
    val name: String,
    val category: String = "other",
    val type: String,
    val rarity: String,
    @SerialName("enhancement_level") val enhancementLevel: Int = 0,
    val quantity: Int = 1,
    @SerialName("equipped_count") val equippedCount: Int = 0,
    @SerialName("available_quantity") val availableQuantity: Int = 0,
    val stats: JsonObject? = null,
    val notes: String? = null,
    val source: String = "manual",
    @SerialName("ocr_confidence") val ocrConfidence: Double? = null,
    @SerialName("updated_at") val updatedAt: String? = null,
    @SerialName("equipped_on") val equippedOn: List<EquippedOn>? = null,
)

@Serializable
data class EquippedOn(
    @SerialName("ship_id") val shipId: Long,
    @SerialName("ship_name") val shipName: String,
    @SerialName("ship_type") val shipType: String? = null,
    val slot: Int,
)

// ----------------------------------------------------------------- Fleets

@Serializable
data class Fleet(
    val id: Long,
    val name: String,
    @SerialName("fleet_type") val fleetType: String = "surface",
    val purpose: String = "general",
    val formation: String? = null,
    val notes: String? = null,
    @SerialName("ship_count") val shipCount: Int = 0,
    val ships: List<FleetAssignment> = emptyList(),
    @SerialName("updated_at") val updatedAt: String? = null,
)

@Serializable
data class FleetAssignment(
    val position: String,
    val slot: Int,
    val flagship: Boolean = false,
    val ship: FleetShip,
)

@Serializable
data class FleetShip(
    val id: Long,
    @SerialName("game_id") val gameId: Long? = null,
    val name: String,
    @SerialName("ship_type") val shipType: String,
    val rarity: String,
    val faction: String,
    val level: Int = 1,
    @SerialName("limit_break") val limitBreak: Int = 0,
    val retrofitted: Boolean = false,
    @SerialName("thumbnail_url") val thumbnailUrl: String? = null,
)

// ------------------------------------------------------------- Collection

@Serializable
data class CollectionStats(
    val ships: ShipTotals,
    val collection: Completion,
    val equipment: EquipmentTotals,
    val fleets: FleetTotals,
    @SerialName("last_updated") val lastUpdated: String? = null,
    val history: List<Snapshot> = emptyList(),
)

@Serializable
data class ShipTotals(
    val owned: Int = 0,
    val tracked: Int = 0,
    @SerialName("not_owned") val notOwned: Int = 0,
    @SerialName("level_120_plus") val level120Plus: Int = 0,
    @SerialName("max_level") val maxLevel: Int = 0,
    @SerialName("max_limit_break") val maxLimitBreak: Int = 0,
    val retrofitted: Int = 0,
    val oathed: Int = 0,
    val unidentified: Int = 0,
    @SerialName("average_level") val averageLevel: Double? = null,
    @SerialName("by_rarity") val byRarity: Map<String, Int> = emptyMap(),
    @SerialName("by_faction") val byFaction: Map<String, Int> = emptyMap(),
    @SerialName("by_type") val byType: Map<String, Int> = emptyMap(),
)

@Serializable
data class Completion(
    @SerialName("reference_ships") val referenceShips: Int = 0,
    @SerialName("owned_reference_ships") val ownedReferenceShips: Int = 0,
    @SerialName("missing_ships") val missingShips: Int = 0,
    @SerialName("completion_percent") val completionPercent: Double? = null,
    @SerialName("by_faction") val byFaction: List<FactionCompletion> = emptyList(),
    val note: String? = null,
)

@Serializable
data class FactionCompletion(val faction: String, val owned: Int, val total: Int, val percent: Double)

@Serializable
data class EquipmentTotals(
    val stacks: Int = 0,
    val total: Int = 0,
    val equipped: Int = 0,
)

@Serializable
data class FleetTotals(val count: Int = 0)

@Serializable
data class Snapshot(
    val date: String,
    @SerialName("ships_owned") val shipsOwned: Int = 0,
    @SerialName("completion_percent") val completionPercent: Double? = null,
)

// ------------------------------------------------------------------- Sync

@Serializable
data class SyncStatus(
    @SerialName("server_time") val serverTime: String? = null,
    @SerialName("api_version") val apiVersion: String? = null,
    @SerialName("schema_version") val schemaVersion: String? = null,
    val counts: Map<String, Int> = emptyMap(),
    @SerialName("last_data_change") val lastDataChange: String? = null,
    val reference: ReferenceStatus? = null,
    @SerialName("last_import") val lastImport: ImportHistoryEntry? = null,
)

@Serializable
data class ReferenceStatus(
    val ships: Int = 0,
    @SerialName("data_version") val dataVersion: String? = null,
    @SerialName("last_synced_at") val lastSyncedAt: String? = null,
    val provider: String? = null,
)

@Serializable
data class ReferenceSyncResult(
    val status: String,
    @SerialName("data_version") val dataVersion: String? = null,
    val created: Int = 0,
    val updated: Int = 0,
    val unchanged: Int = 0,
    val removed: Int = 0,
    val ships: Int? = null,
    @SerialName("personal_ships_linked") val personalShipsLinked: Int = 0,
    @SerialName("total_reference_ships") val totalReferenceShips: Int? = null,
    val message: String? = null,
)

// ----------------------------------------------------------------- Import

@Serializable
data class ImportResult(
    @SerialName("dry_run") val dryRun: Boolean = false,
    val format: String = "",
    @SerialName("entity_type") val entityType: String = "",
    val mode: String = "merge",
    @SerialName("on_duplicate") val onDuplicate: String? = null,
    val strict: Boolean = false,
    @SerialName("include_unowned") val includeUnowned: Boolean? = null,
    val filename: String? = null,
    @SerialName("previously_imported") val previouslyImported: PreviousImport? = null,
    @SerialName("import_id") val importId: Long? = null,
    val status: String = "",
    val message: String? = null,
    val totals: ImportTotals = ImportTotals(),
    val rows: List<ImportRow> = emptyList(),
    @SerialName("rows_truncated") val rowsTruncated: Boolean = false,
    val errors: List<ImportError> = emptyList(),
    val warnings: List<String> = emptyList(),
)

@Serializable
data class PreviousImport(
    @SerialName("import_id") val importId: Long,
    @SerialName("imported_at") val importedAt: String? = null,
)

@Serializable
data class ImportTotals(
    val rows: Int = 0,
    val created: Int = 0,
    val updated: Int = 0,
    val unchanged: Int = 0,
    val skipped: Int = 0,
    val errors: Int = 0,
)

@Serializable
data class ImportRow(
    val entity: String,
    val row: Int,
    val name: String? = null,
    val action: String,
    val changes: Map<String, FieldChange>? = null,
    val messages: List<String> = emptyList(),
)

@Serializable
data class FieldChange(val from: JsonElement? = null, val to: JsonElement? = null)

@Serializable
data class ImportError(
    val entity: String,
    val row: Int,
    val name: String? = null,
    val messages: List<String> = emptyList(),
)

@Serializable
data class ImportHistoryEntry(
    val id: Long,
    val format: String,
    @SerialName("entity_type") val entityType: String = "",
    val mode: String = "merge",
    val filename: String? = null,
    val status: String,
    @SerialName("rows_total") val rowsTotal: Int = 0,
    val created: Int = 0,
    val updated: Int = 0,
    val unchanged: Int = 0,
    val skipped: Int = 0,
    val errors: Int = 0,
    @SerialName("created_at") val createdAt: String? = null,
)

// ------------------------------------------------------------------ Enums

@Serializable
data class Enums(
    @SerialName("ship_rarities") val shipRarities: List<String> = emptyList(),
    @SerialName("equipment_rarities") val equipmentRarities: List<String> = emptyList(),
    @SerialName("ship_types") val shipTypes: List<NamedPosition> = emptyList(),
    @SerialName("equipment_types") val equipmentTypes: List<NamedCategory> = emptyList(),
    @SerialName("equipment_categories") val equipmentCategories: List<String> = emptyList(),
    @SerialName("known_factions") val knownFactions: List<String> = emptyList(),
    @SerialName("reference_factions") val referenceFactions: List<String> = emptyList(),
    @SerialName("fleet_types") val fleetTypes: List<String> = emptyList(),
    @SerialName("fleet_purposes") val fleetPurposes: List<String> = emptyList(),
    val formations: List<String> = emptyList(),
    @SerialName("position_capacity") val positionCapacity: Map<String, Int> = emptyMap(),
    @SerialName("fleet_type_positions") val fleetTypePositions: Map<String, List<String>> = emptyMap(),
    val limits: Limits = Limits(),
) {
    /** Fleet position a hull type belongs to: main, vanguard, submarine or any. */
    fun positionOf(shipType: String): String =
        shipTypes.firstOrNull { it.name.equals(shipType, ignoreCase = true) }?.position ?: "any"

    val allFactions: List<String> get() = (knownFactions + referenceFactions).distinct().sorted()
}

@Serializable
data class NamedPosition(val name: String, val position: String)

@Serializable
data class NamedCategory(val name: String, val category: String)

@Serializable
data class Limits(
    @SerialName("max_ship_level") val maxShipLevel: Int = 125,
    @SerialName("max_affinity") val maxAffinity: Int = 200,
    @SerialName("max_limit_break") val maxLimitBreak: Int = 3,
    @SerialName("max_stars") val maxStars: Int = 6,
    @SerialName("max_enhancement") val maxEnhancement: Int = 13,
    @SerialName("max_equipment_slot") val maxEquipmentSlot: Int = 6,
)

// ------------------------------------------------------------------ System

@Serializable
data class SystemInfo(
    val app: SystemApp? = null,
    val php: SystemPhp? = null,
    val database: SystemDatabase? = null,
)

@Serializable
data class SystemApp(val name: String? = null, val version: String? = null, val debug: Boolean = false)

@Serializable
data class SystemPhp(
    val version: String? = null,
    @SerialName("memory_limit") val memoryLimit: String? = null,
    @SerialName("post_max_size") val postMaxSize: String? = null,
)

@Serializable
data class SystemDatabase(
    @SerialName("server_version") val serverVersion: String? = null,
    val name: String? = null,
    @SerialName("schema_version") val schemaVersion: Int? = null,
    @SerialName("size_bytes") val sizeBytes: Long? = null,
    val tables: Map<String, Long> = emptyMap(),
    @SerialName("missing_tables") val missingTables: List<String> = emptyList(),
)
