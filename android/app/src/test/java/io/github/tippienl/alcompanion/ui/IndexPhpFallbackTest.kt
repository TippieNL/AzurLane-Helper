package io.github.tippienl.alcompanion.ui

import androidx.compose.ui.test.ExperimentalTestApi
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.printToString
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import io.github.tippienl.alcompanion.AlcApplication
import io.github.tippienl.alcompanion.appContainer
import io.github.tippienl.alcompanion.ui.settings.SettingsScreen
import io.github.tippienl.alcompanion.ui.theme.AlcTheme
import kotlinx.coroutines.runBlocking
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.annotation.Config

/**
 * Apache that ignores .htaccess (KSWEB with AllowOverride None): /api/... is a
 * web server 404, only /index.php/api/... reaches PHP, and PHP never sees the
 * Authorization header. Settings must find the working URL, and requests must
 * still authenticate through X-API-Key.
 */
@OptIn(ExperimentalTestApi::class)
@RunWith(AndroidJUnit4::class)
@Config(application = TestApplication::class, sdk = [36])
class IndexPhpFallbackTest {
    @get:Rule
    val compose = createComposeRule()

    private val server = MockWebServer()
    private val token = "alc_" + "0123456789abcdef".repeat(3)

    private val apache404 = MockResponse.Builder()
        .code(404)
        .setHeader("Content-Type", "text/html")
        .body("<!DOCTYPE HTML><html><head><title>404 Not Found</title></head><body><h1>Not Found</h1>" +
            "<p>The requested URL was not found on this server.</p></body></html>")
        .build()

    private fun json(code: Int, body: String) = MockResponse.Builder()
        .code(code)
        .setHeader("Content-Type", "application/json")
        .body(body)
        .build()

    @Before
    fun setUp() {
        server.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse = when (request.url.encodedPath) {
                "/azurlane/index.php/api/health" -> json(
                    200,
                    """{"success":true,"data":{"status":"ok","service":"Azur Lane Companion API","version":"1.0.0",
                       "database":{"status":"ok","latency_ms":2}}}""",
                )
                "/azurlane/index.php/api/sync/status" ->
                    if (request.headers["X-API-Key"] == token) {
                        json(200, """{"success":true,"data":{"counts":{"ships":3}}}""")
                    } else {
                        json(401, """{"success":false,"error":{"code":"unauthorized","message":"Missing API key."}}""")
                    }
                else -> apache404
            }
        }
        server.start()
        val app = ApplicationProvider.getApplicationContext<AlcApplication>()
        runBlocking { app.appContainer.settingsStore.saveConnection(server.url("/azurlane").toString(), token) }
    }

    @After
    fun tearDown() {
        server.close()
    }

    private fun waitForText(text: String, timeoutMs: Long = 10_000) {
        try {
            compose.waitUntilAtLeastOneExists(hasText(text, substring = true, ignoreCase = true), timeoutMs)
        } catch (e: Throwable) {
            throw AssertionError("\"$text\" not shown. Screen:\n" + compose.onRoot(useUnmergedTree = true).printToString(), e)
        }
    }

    @Test
    fun offersIndexPhpUrlAndAuthenticatesWithoutAuthorizationHeader() {
        compose.setContent { AlcTheme { SettingsScreen() } }

        waitForText("Test connection")
        compose.onAllNodesWithText("Test connection").onFirst().performScrollTo().performClick()
        waitForText("The API does answer at")
        waitForText("/azurlane/index.php")

        compose.onAllNodesWithText("Use this URL").onFirst().performScrollTo().performClick()
        waitForText("accepted")
        waitForText("Ships")

        val app = ApplicationProvider.getApplicationContext<AlcApplication>()
        val saved = runBlocking { app.appContainer.settingsStore.current() }
        assertEquals(server.url("/azurlane/index.php").toString().trimEnd('/'), saved.baseUrl)
        assertEquals(token, saved.apiToken)
    }
}
