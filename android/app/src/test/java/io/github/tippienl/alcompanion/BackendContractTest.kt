package io.github.tippienl.alcompanion

import io.github.tippienl.alcompanion.data.api.ApiClient
import io.github.tippienl.alcompanion.data.api.ApiException
import io.github.tippienl.alcompanion.data.api.CompanionApi
import io.github.tippienl.alcompanion.data.api.ImportOptions
import io.github.tippienl.alcompanion.data.api.ListQuery
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeTrue
import org.junit.Test
import kotlin.time.Duration.Companion.seconds

/**
 * Contract test against a REAL backend: every endpoint the app uses is called
 * and decoded with the app's own models, so a mismatch between the database,
 * the API and the Android models fails here.
 *
 * Skipped unless both variables are set (write or admin token):
 *   ALC_TEST_URL=http://localhost/azurlane ALC_TEST_TOKEN=alc_… ./gradlew testDebugUnitTest
 *
 * It only creates uniquely named test records and deletes them again; imports
 * are dry runs, so existing data is never changed.
 */
class BackendContractTest {
    private val url = System.getenv("ALC_TEST_URL")
    private val token = System.getenv("ALC_TEST_TOKEN")
    private val api by lazy { CompanionApi(ApiClient(connection = { ApiClient.Connection(url.orEmpty(), token.orEmpty()) })) }

    private fun requireBackend() = assumeTrue("ALC_TEST_URL/ALC_TEST_TOKEN not set", !url.isNullOrBlank() && !token.isNullOrBlank())

    @Test
    fun readEndpointsDecode() = runTest(timeout = 60.seconds) {
        requireBackend()
        assertEquals("ok", api.health().status)
        val sync = api.syncStatus()
        assertNotNull(sync.apiVersion)
        val enums = api.enums()
        assertTrue(enums.shipRarities.contains("Super Rare"))
        assertEquals("vanguard", enums.positionOf("Destroyer"))
        val stats = api.collectionStats()
        assertTrue(stats.ships.owned >= 0)

        val ships = api.ships(ListQuery(perPage = 200, filters = mapOf("owned" to null)))
        ships.items.firstOrNull()?.let { first ->
            val detail = api.ship(first.id)
            assertEquals(first.name, detail.name)
            assertNotNull(detail.equipment)
            assertNotNull(detail.fleets)
        }
        // A linked ship carries reference data: stats, skills and slots must decode.
        ships.items.firstOrNull { it.gameId != null }?.let { linked ->
            val reference = api.ship(linked.id).reference
            assertNotNull(reference)
            assertNotNull(reference!!.stats)
        }
        api.equipment(ListQuery(perPage = 200)).items.firstOrNull()?.let { api.equipmentItem(it.id) }
        api.fleets().items.firstOrNull()?.let { api.fleet(it.id) }
        api.importHistory()
        assertTrue(api.backupFile().decodeToString().contains("\"azurlane-companion\""))
        if (sync.reference?.ships ?: 0 > 0) assertTrue(api.referenceShips("a").isNotEmpty())
        // system/info needs an admin token; a write token gets 403.
        try {
            assertNotNull(api.systemInfo().database)
        } catch (e: ApiException.Http) {
            assertEquals(403, e.status)
        }
    }

    @Test
    fun writeRoundTripCleansUpAfterItself() = runTest(timeout = 60.seconds) {
        requireBackend()
        val suffix = System.currentTimeMillis().toString().takeLast(8)
        val shipName = "Contract Test DD $suffix"
        val equipName = "Contract Test Gun $suffix"
        var shipId: Long? = null
        var equipmentId: Long? = null
        var fleetId: Long? = null
        try {
            val ship = api.createShip(buildJsonObject {
                put("name", shipName); put("rarity", "R"); put("faction", "USS"); put("ship_type", "DD"); put("level", 50)
            })
            shipId = ship.id
            assertEquals("Rare", ship.rarity)
            assertEquals("Eagle Union", ship.faction)
            assertEquals("Destroyer", ship.shipType)

            val gun = api.createEquipment(buildJsonObject {
                put("name", equipName); put("type", "DD Gun"); put("rarity", "Elite"); put("enhancement_level", 10); put("quantity", 1)
                put("stats", buildJsonObject { put("firepower", 12) })
            })
            equipmentId = gun.id
            assertEquals("weapon", gun.category)

            val equipped = api.setLoadout(ship.id, mapOf(1 to gun.id))
            assertEquals(gun.id, equipped.equipment!!.single().equipmentId)
            assertEquals(0, api.equipmentItem(gun.id).availableQuantity)

            // The ship is not linked to reference data, so it may not be un-owned while equipped.
            try {
                api.updateShip(ship.id, buildJsonObject { put("owned", false) })
                throw AssertionError("un-owning an equipped ship must fail")
            } catch (e: ApiException.Http) {
                assertTrue(e.status in setOf(409, 422))
            }

            val fleet = api.createFleet(buildJsonObject {
                put("name", "Contract Test Fleet $suffix"); put("formation", "double line")
                put("ships", kotlinx.serialization.json.buildJsonArray {
                    add(buildJsonObject { put("ship_id", ship.id); put("position", "vanguard") })
                })
            })
            fleetId = fleet.id
            assertEquals("double_line", fleet.formation)
            assertEquals("vanguard", fleet.ships.single().position)
            assertEquals(fleet.id, api.ship(ship.id).fleets!!.single().fleetId)

            // A destroyer can't be placed in the main fleet.
            try {
                api.updateFleet(fleet.id, buildJsonObject {
                    put("ships", kotlinx.serialization.json.buildJsonArray {
                        add(buildJsonObject { put("ship_id", ship.id); put("position", "main") })
                    })
                })
                throw AssertionError("a destroyer in the main fleet must be refused")
            } catch (e: ApiException.Http) {
                assertEquals(422, e.status)
            }
        } finally {
            fleetId?.let { api.deleteFleet(it) }
            shipId?.let { api.deleteShip(it) }
            equipmentId?.let { api.deleteEquipment(it) }
        }
    }

    @Test
    fun importPreviewDecodesAndChangesNothing() = runTest(timeout = 60.seconds) {
        requireBackend()
        val before = api.syncStatus().counts
        val csv = "name,rarity,faction,type,level\nContract Csv Ship,R,USS,DD,30\nContract Csv Ship,R,USS,DD,31\n"
        val result = api.importFile(csv.toByteArray(), isCsv = true, ImportOptions(dryRun = true, csvType = "ships", filename = "contract.csv"))
        assertTrue(result.dryRun)
        assertEquals("csv", result.format)
        assertEquals(2, result.totals.rows)
        assertEquals(1, result.totals.created)
        // The second row duplicates the first one in the same file.
        assertEquals(1, result.totals.errors)
        assertTrue(result.errors.single().messages.single().contains("duplicate"))

        val json = """{"ships":[{"name":"Contract Json Ship","rarity":"N","faction":"KMS","ship_type":"CL"}]}"""
        val jsonResult = api.importFile(json.toByteArray(), isCsv = false, ImportOptions(dryRun = true, filename = "contract.json"))
        assertEquals(1, jsonResult.totals.created)
        assertEquals(before, api.syncStatus().counts)
    }
}
