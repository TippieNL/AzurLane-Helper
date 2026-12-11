package io.github.tippienl.alcompanion.ui

import androidx.compose.ui.test.ExperimentalTestApi
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.printToString
import androidx.test.ext.junit.runners.AndroidJUnit4
import io.github.tippienl.alcompanion.AlcApplication
import io.github.tippienl.alcompanion.AppContainer
import io.github.tippienl.alcompanion.MainActivity
import io.github.tippienl.alcompanion.data.settings.TokenCipher
import kotlinx.coroutines.runBlocking
import org.junit.Assume.assumeTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.annotation.Config

/** Robolectric has no Android Keystore; the JVM test stores the token as-is. */
class PlainTokenCipher : TokenCipher {
    override fun encrypt(plain: String) = plain
    override fun decrypt(stored: String) = stored
}

class TestApplication : AlcApplication() {
    override fun createContainer() = AppContainer(this, PlainTokenCipher()).also { container ->
        val url = System.getenv("ALC_TEST_URL")
        val token = System.getenv("ALC_TEST_TOKEN")
        if (!url.isNullOrBlank() && !token.isNullOrBlank()) {
            runBlocking { container.settingsStore.saveConnection(url, token) }
        }
    }
}

/**
 * Renders the real app on the JVM against a real backend and walks through
 * every tab and a ship detail page, so a crash while composing real data is
 * caught without a device. Skipped unless ALC_TEST_URL / ALC_TEST_TOKEN are
 * set (see BackendContractTest).
 */
@OptIn(ExperimentalTestApi::class)
@RunWith(AndroidJUnit4::class)
@Config(application = TestApplication::class, sdk = [36])
class AppSmokeTest {
    @get:Rule
    val compose = createAndroidComposeRule<MainActivity>()

    private fun waitForText(text: String, timeoutMs: Long = 20_000) {
        try {
            compose.waitUntilAtLeastOneExists(hasText(text, substring = true, ignoreCase = true), timeoutMs)
        } catch (e: Throwable) {
            // Show what was on screen instead, to make failures easy to diagnose.
            throw AssertionError("\"$text\" not shown. Screen:\n" + compose.onRoot(useUnmergedTree = true).printToString(), e)
        }
    }

    private fun back() {
        compose.onAllNodes(hasContentDescription("Back")).onFirst().performClick()
        compose.waitForIdle()
    }

    private fun openTab(label: String) {
        compose.onAllNodes(hasContentDescription(label)).onFirst().performClick()
        compose.waitForIdle()
    }

    @Test
    fun everyScreenRendersRealData() {
        assumeTrue(!System.getenv("ALC_TEST_URL").isNullOrBlank() && !System.getenv("ALC_TEST_TOKEN").isNullOrBlank())

        waitForText("Backend online")
        waitForText("Ships owned")

        openTab("Ships")
        waitForText("Belfast")
        compose.onAllNodesWithText("Belfast").onFirst().performClick()
        waitForText("Base stats")
        waitForText("Equipment efficiency")
        waitForText("Limit breaks")
        compose.onAllNodes(hasContentDescription("Edit")).onFirst().performClick()
        waitForText("Save changes")
        back()
        back()

        compose.onAllNodes(hasContentDescription("Add ship")).onFirst().performClick()
        waitForText("Type to search the reference catalogue")
        back()

        openTab("Equipment")
        waitForText("free")
        compose.onAllNodes(hasText("free", substring = true)).onFirst().performClick()
        waitForText("Inventory")
        back()

        openTab("Fleets")
        waitForText("avg. Lv")
        compose.onAllNodes(hasText("avg. Lv", substring = true)).onFirst().performClick()
        waitForText("Overview")
        compose.onAllNodes(hasContentDescription("Edit fleet")).onFirst().performClick()
        waitForText("Formation")
        back()
        back()

        openTab("Import")
        waitForText("Import history")

        openTab("Settings")
        waitForText("Backend connection")
        compose.onAllNodesWithText("Test connection").onFirst().performClick()
        waitForText("accepted")
    }
}
