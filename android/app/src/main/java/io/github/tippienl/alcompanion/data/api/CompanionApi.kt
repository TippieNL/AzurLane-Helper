package io.github.tippienl.alcompanion.data.api

import kotlinx.serialization.KSerializer
import kotlinx.serialization.builtins.ListSerializer
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.buildJsonArray
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.put

/** Sorting and filtering for list endpoints (all optional). */
data class ListQuery(
    val search: String? = null,
    val filters: Map<String, String?> = emptyMap(),
    val sort: String? = null,
    val order: String? = null,
    val page: Int = 1,
    val perPage: Int = 100,
) {
    fun toParams(): Map<String, String?> = filters + mapOf(
        "search" to search?.trim()?.takeIf { it.isNotEmpty() },
        "sort" to sort,
        "order" to order,
        "page" to page.toString(),
        "per_page" to perPage.toString(),
    )
}

/** Import options, see docs/api.md "Import". */
data class ImportOptions(
    val dryRun: Boolean,
    val mode: String = "merge",
    val onDuplicate: String = "update",
    val csvType: String = "ships",
    /** Any invalid row aborts the whole import. */
    val strict: Boolean = false,
    val filename: String? = null,
) {
    fun toParams(): Map<String, String?> = mapOf(
        "dry_run" to if (dryRun) "1" else "0",
        "mode" to mode,
        // The API requires this explicit confirmation for a real replace.
        "confirm" to if (mode == "replace" && !dryRun) "replace" else null,
        "on_duplicate" to onDuplicate,
        "strict" to if (strict) "1" else "0",
        "type" to csvType,
        "filename" to filename,
    )
}

/** Typed access to every REST endpoint the app uses. */
class CompanionApi(private val client: ApiClient) {

    // ---------------------------------------------------------- system
    suspend fun health(): Health = client.decode(Health.serializer(), client.get("/api/health", auth = false).data)

    suspend fun syncStatus(): SyncStatus = client.decode(SyncStatus.serializer(), client.get("/api/sync/status").data)

    suspend fun systemInfo(): SystemInfo = client.decode(SystemInfo.serializer(), client.get("/api/system/info").data)

    suspend fun enums(): Enums = client.decode(Enums.serializer(), client.get("/api/reference/enums").data)

    suspend fun collectionStats(historyDays: Int = 30): CollectionStats = client.decode(
        CollectionStats.serializer(),
        client.get("/api/collection/stats", mapOf("history_days" to historyDays.toString())).data,
    )

    // ----------------------------------------------------------- ships
    suspend fun ships(query: ListQuery): Page<Ship> = page(Ship.serializer(), client.get("/api/ships", query.toParams()))

    suspend fun ship(id: Long): Ship = client.decode(Ship.serializer(), client.get("/api/ships/$id").data)

    suspend fun createShip(payload: JsonObject): Ship = client.decode(Ship.serializer(), client.post("/api/ships", payload).data)

    suspend fun updateShip(id: Long, payload: JsonObject): Ship =
        client.decode(Ship.serializer(), client.put("/api/ships/$id", payload).data)

    suspend fun deleteShip(id: Long) {
        client.delete("/api/ships/$id")
    }

    /** Replaces the whole loadout; [slots] maps slot number (1-6) to equipment id. */
    suspend fun setLoadout(shipId: Long, slots: Map<Int, Long>): Ship = updateShip(shipId, buildJsonObject {
        put("equipment", buildJsonArray {
            slots.toSortedMap().forEach { (slot, equipmentId) ->
                add(buildJsonObject { put("slot", slot); put("equipment_id", equipmentId) })
            }
        })
    })

    // ------------------------------------------------------- equipment
    suspend fun equipment(query: ListQuery): Page<Equipment> =
        page(Equipment.serializer(), client.get("/api/equipment", query.toParams()))

    suspend fun equipmentItem(id: Long): Equipment =
        client.decode(Equipment.serializer(), client.get("/api/equipment/$id").data)

    suspend fun createEquipment(payload: JsonObject): Equipment =
        client.decode(Equipment.serializer(), client.post("/api/equipment", payload).data)

    suspend fun updateEquipment(id: Long, payload: JsonObject): Equipment =
        client.decode(Equipment.serializer(), client.put("/api/equipment/$id", payload).data)

    suspend fun deleteEquipment(id: Long) {
        client.delete("/api/equipment/$id")
    }

    // ---------------------------------------------------------- fleets
    suspend fun fleets(query: ListQuery = ListQuery(perPage = 200, sort = "name")): Page<Fleet> =
        page(Fleet.serializer(), client.get("/api/fleets", query.toParams()))

    suspend fun fleet(id: Long): Fleet = client.decode(Fleet.serializer(), client.get("/api/fleets/$id").data)

    suspend fun createFleet(payload: JsonObject): Fleet = client.decode(Fleet.serializer(), client.post("/api/fleets", payload).data)

    suspend fun updateFleet(id: Long, payload: JsonObject): Fleet =
        client.decode(Fleet.serializer(), client.put("/api/fleets/$id", payload).data)

    suspend fun deleteFleet(id: Long) {
        client.delete("/api/fleets/$id")
    }

    // ------------------------------------------------------- reference
    suspend fun referenceShips(search: String, perPage: Int = 20): List<ReferenceShip> =
        page(ReferenceShip.serializer(), client.get("/api/reference/ships", mapOf("search" to search, "per_page" to perPage.toString(), "sort" to "name"))).items

    /** Downloads the reference catalogue on the server (admin token required). */
    suspend fun syncReference(force: Boolean): ReferenceSyncResult = client.decode(
        ReferenceSyncResult.serializer(),
        client.post("/api/reference/sync", null, mapOf("force" to if (force) "1" else null)).data,
    )

    // ------------------------------------------------- import / export
    suspend fun importFile(bytes: ByteArray, isCsv: Boolean, options: ImportOptions): ImportResult {
        val path = if (isCsv) "/api/import/csv" else "/api/import/json"
        val contentType = if (isCsv) "text/csv; charset=utf-8" else "application/json; charset=utf-8"
        return client.decode(ImportResult.serializer(), client.postRaw(path, bytes, contentType, options.toParams()).data)
    }

    suspend fun importHistory(perPage: Int = 20): List<ImportHistoryEntry> =
        page(ImportHistoryEntry.serializer(), client.get("/api/import/history", mapOf("per_page" to perPage.toString()))).items

    /** The full backup document (format "azurlane-companion"), as bytes ready to save. */
    suspend fun backupFile(): ByteArray = client.download("/api/export/json", mapOf("download" to "1"))

    // ---------------------------------------------------------- helpers
    private fun <T> page(serializer: KSerializer<T>, envelope: Envelope): Page<T> {
        val items = client.decode(ListSerializer(serializer), envelope.data as? JsonArray ?: JsonArray(emptyList()))
        val pagination = envelope.meta?.get("pagination")?.jsonObject
            ?.let { client.decode(Pagination.serializer(), it) }
            ?: Pagination(total = items.size, totalPages = 1)
        return Page(items, pagination)
    }
}
