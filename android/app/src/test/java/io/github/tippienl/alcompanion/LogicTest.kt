package io.github.tippienl.alcompanion

import io.github.tippienl.alcompanion.data.api.FleetShip
import io.github.tippienl.alcompanion.data.api.Limits
import io.github.tippienl.alcompanion.data.settings.SettingsStore
import io.github.tippienl.alcompanion.ui.equipment.EquipmentForm
import io.github.tippienl.alcompanion.ui.fleets.FleetForm
import io.github.tippienl.alcompanion.ui.fleets.SlotKey
import io.github.tippienl.alcompanion.ui.importer.ImportViewModel
import io.github.tippienl.alcompanion.ui.ships.Ownership
import io.github.tippienl.alcompanion.ui.ships.ShipFilter
import io.github.tippienl.alcompanion.ui.ships.ShipForm
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class LogicTest {

    @Test
    fun baseUrlIsNormalised() {
        assertEquals("http://127.0.0.1:8080/azurlane", SettingsStore.normalizeBaseUrl("  127.0.0.1:8080/azurlane/ "))
        assertEquals("https://al.example.org/azurlane", SettingsStore.normalizeBaseUrl("https://al.example.org/azurlane//"))
        assertEquals("", SettingsStore.normalizeBaseUrl("   "))
    }

    @Test
    fun equipmentStatsParseNumbersAndText() {
        val stats = EquipmentForm.parseStats("firepower: 25\nreload = 7.5\n\narmor: Light")!!
        assertEquals(25, stats["firepower"]!!.jsonPrimitive.int)
        assertEquals("7.5", stats["reload"]!!.jsonPrimitive.content)
        assertEquals("Light", stats["armor"]!!.jsonPrimitive.content)
        assertNull(EquipmentForm.parseStats("  \n "))
    }

    @Test
    fun equipmentFormRejectsBadInput() {
        val form = EquipmentForm(name = "Twin 152mm", type = "CL Gun", rarity = "Elite", enhancement = "14", quantity = "1", stats = "no separator")
        val problems = form.validate(Limits(), equippedCount = 2)
        assertTrue(problems.any { it.startsWith("Enhancement") })
        assertTrue(problems.any { it.contains("currently equipped") })
        assertTrue(problems.any { it.contains("key: value") })
    }

    @Test
    fun csvDetection() {
        assertTrue(ImportViewModel.detectCsv("AL_fleet_tech.csv", null, "{".toByteArray()))
        assertFalse(ImportViewModel.detectCsv("backup.json", "text/csv", "a,b".toByteArray()))
        assertFalse(ImportViewModel.detectCsv("download", "application/json", "x".toByteArray()))
        // No extension, no useful MIME type: sniff the content (BOM and whitespace ignored).
        assertFalse(ImportViewModel.detectCsv("download", "application/octet-stream", "﻿  [{\"name\":1}]".toByteArray()))
        assertTrue(ImportViewModel.detectCsv("download", "application/octet-stream", "name,level\nAyanami,105".toByteArray()))
    }

    @Test
    fun shipFormValidationAndPayload() {
        val invalid = ShipForm(name = "Belfast", level = "126", oathed = true, affinity = "50", retrofitted = true, retrofitAvailable = false)
        val problems = invalid.validate(Limits())
        assertTrue(problems.any { it.startsWith("Level") })
        assertTrue(problems.any { it.contains("oath") })
        assertTrue(problems.any { it.contains("no retrofit") })

        val payload = ShipForm(name = " Belfast ", level = "120", limitBreak = "3", affinity = "100", oathed = true).toPayload()
        assertEquals("Belfast", payload["name"]!!.jsonPrimitive.content)
        // Empty rarity/faction/type are left to the reference data.
        assertFalse("rarity" in payload)
        assertFalse("stars" in payload)
        assertEquals(JsonNull, payload["notes"])
    }

    @Test
    fun shipFilterQuery() {
        val params = ShipFilter(search = "a", rarities = linkedSetOf("Super Rare", "Ultra Rare"), ownership = Ownership.ALL, sort = "level", descending = true)
            .toQuery(2).toParams()
        assertEquals("Super Rare,Ultra Rare", params["rarity"])
        assertNull(params["owned"])
        assertNull(params["faction"])
        assertEquals("desc", params["order"])
        assertEquals("2", params["page"])
    }

    @Test
    fun submarineFleetHasNoFormationAndKeepsSlots() {
        val sub = FleetShip(id = 7, name = "I-19", shipType = "Submarine", rarity = "Super Rare", faction = "Sakura Empire")
        val payload = FleetForm(name = "Subs", fleetType = "submarine", formation = "line_ahead", ships = mapOf(SlotKey("submarine", 2) to sub)).toPayload()
        assertEquals(JsonNull, payload["formation"])
        val ship = payload["ships"]!!.jsonArray.single().jsonObject
        assertEquals(7, ship["ship_id"]!!.jsonPrimitive.int)
        assertEquals(2, ship["slot"]!!.jsonPrimitive.int)
    }

    @Test
    fun fleetFormRejectsDuplicateShip() {
        val ship = FleetShip(id = 1, name = "Hood", shipType = "Battlecruiser", rarity = "Super Rare", faction = "Royal Navy")
        val form = FleetForm(name = "Main", ships = mapOf(SlotKey("main", 1) to ship, SlotKey("main", 2) to ship))
        assertTrue(form.validate().any { it.contains("once") })
    }
}
