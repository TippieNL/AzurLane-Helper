package io.github.tippienl.alcompanion

import io.github.tippienl.alcompanion.data.api.ApiClient
import io.github.tippienl.alcompanion.data.api.ApiException
import io.github.tippienl.alcompanion.data.api.CompanionApi
import io.github.tippienl.alcompanion.data.api.ListQuery
import kotlinx.coroutines.test.runTest
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Before
import org.junit.Test

/** Talks to a local MockWebServer with responses copied from the real backend. */
class ApiClientTest {
    private lateinit var server: MockWebServer
    private val token = "alc_" + "ab".repeat(24)

    @Before
    fun setUp() {
        server = MockWebServer()
        server.start()
    }

    @After
    fun tearDown() {
        server.close()
    }

    private fun client(token: String = this.token) = ApiClient(connection = {
        ApiClient.Connection(server.url("/azurlane/").toString(), token)
    })

    private fun json(code: Int, body: String) = MockResponse.Builder()
        .code(code)
        .addHeader("Content-Type", "application/json")
        .body(body)
        .build()

    private inline fun <reified E : Throwable> expect(block: () -> Unit): E {
        try {
            block()
        } catch (e: Throwable) {
            if (e is E) return e
            throw AssertionError("Expected ${E::class.simpleName}, got ${e::class.simpleName}: ${e.message}", e)
        }
        fail("Expected ${E::class.simpleName}")
        throw IllegalStateException()
    }

    @Test
    fun listDecodesItemsAndPaginationAndSendsTokenAndFilters() = runTest {
        server.enqueue(
            json(
                200,
                """{"success":true,"data":[{"id":327,"game_id":30105,"name":"Ayanami","rarity":"Elite",
                   "faction":"Sakura Empire","ship_type":"Destroyer","level":105,"limit_break":3,
                   "retrofit_available":true,"owned":true,"unknown_future_field":1}],
                   "meta":{"pagination":{"page":1,"per_page":60,"total":1,"total_pages":1}}}""",
            ),
        )
        val page = CompanionApi(client()).ships(
            ListQuery(search = " aya ", filters = mapOf("rarity" to "Elite", "faction" to null), sort = "level", order = "desc", perPage = 60),
        )

        assertEquals(1, page.items.size)
        assertEquals("Ayanami", page.items[0].name)
        assertEquals(3, page.items[0].limitBreak)
        assertEquals(1, page.pagination.totalPages)

        val request = server.takeRequest()
        assertEquals("Bearer $token", request.headers["Authorization"])
        assertEquals(token, request.headers["X-API-Key"])
        assertEquals("/azurlane/api/ships", request.url.encodedPath)
        assertEquals("aya", request.url.queryParameter("search"))
        assertEquals("Elite", request.url.queryParameter("rarity"))
        // Null filters are not sent at all.
        assertEquals(null, request.url.queryParameter("faction"))
        assertEquals("60", request.url.queryParameter("per_page"))
    }

    @Test
    fun validationErrorKeepsCodeMessageAndFieldDetails() = runTest {
        server.enqueue(
            json(
                422,
                """{"success":false,"error":{"code":"validation_failed","message":"The submitted data is invalid.",
                   "details":{"fields":{"rarity":["must be one of: Normal, Rare"],"level":["must be an integer between 1 and 125"]}},
                   "request_id":"c85c3ea2af801ce6"}}""",
            ),
        )
        val e = expect<ApiException.Http> { CompanionApi(client()).createShip(kotlinx.serialization.json.buildJsonObject { }) }
        assertEquals(422, e.status)
        assertEquals("validation_failed", e.code)
        assertEquals("c85c3ea2af801ce6", e.requestId)
        assertTrue(e.details.contains("level: must be an integer between 1 and 125"))
        assertEquals(2, e.details.size)
    }

    @Test
    fun invalidTokenIsHttp401() = runTest {
        server.enqueue(json(401, """{"success":false,"error":{"code":"invalid_token","message":"API key is invalid, expired or revoked."}}"""))
        val e = expect<ApiException.Http> { CompanionApi(client()).syncStatus() }
        assertEquals(401, e.status)
        assertEquals("invalid_token", e.code)
    }

    @Test
    fun nonApiErrorPageGetsAHelpfulMessage() = runTest {
        server.enqueue(MockResponse.Builder().code(404).body("<html>Not Found</html>").build())
        val e = expect<ApiException.Http> { CompanionApi(client()).health() }
        assertEquals("http_404", e.code)
        assertTrue(e.message!!.contains("Check the backend URL"))
    }

    @Test
    fun emptyServerErrorPointsAtTheLikelyCauses() = runTest {
        // What PHP sends when it dies before the API runs (display_errors off).
        server.enqueue(MockResponse.Builder().code(500).body("").build())
        val e = expect<ApiException.Http> { CompanionApi(client()).health() }
        assertEquals("http_500", e.code)
        assertTrue(e.message!!.contains("config/config.php"))
        assertTrue(e.message!!.contains("PHP older than 8.0"))
    }

    @Test
    fun webServerErrorPageIsQuotedAsPlainText() = runTest {
        server.enqueue(
            MockResponse.Builder().code(500)
                .body("<html><head><style>b{}</style><title>500</title></head><body><h1>500 Internal Server Error</h1><p>FastCGI backend not running</p></body></html>")
                .build(),
        )
        val e = expect<ApiException.Http> { CompanionApi(client()).health() }
        assertTrue(e.message!!.contains("\"500 500 Internal Server Error FastCGI backend not running\""))
        assertTrue(!e.message!!.contains("<"))
    }

    @Test
    fun apiServerErrorKeepsTheApiMessage() = runTest {
        server.enqueue(
            json(
                500,
                """{"success":false,"error":{"code":"server_not_configured","message":"config/config.php has a PHP syntax error on line 15."}}""",
            ),
        )
        val e = expect<ApiException.Http> { CompanionApi(client()).health() }
        assertEquals("server_not_configured", e.code)
        assertEquals("config/config.php has a PHP syntax error on line 15.", e.message)
    }

    @Test
    fun successResponseThatIsNotApiJsonIsAProtocolError() = runTest {
        server.enqueue(MockResponse.Builder().code(200).body("<html>KSWEB default page</html>").build())
        expect<ApiException.Protocol> { CompanionApi(client()).health() }
    }

    @Test
    fun missingTokenFailsBeforeAnyRequest() = runTest {
        expect<ApiException.NotConfigured> { CompanionApi(client(token = "")).syncStatus() }
        assertEquals(0, server.requestCount)
    }

    @Test
    fun healthNeedsNoToken() = runTest {
        server.enqueue(json(200, """{"success":true,"data":{"status":"ok","database":{"status":"ok","latency_ms":2}}}"""))
        val health = CompanionApi(client(token = "")).health()
        assertEquals("ok", health.status)
        val request = server.takeRequest()
        assertEquals(null, request.headers["Authorization"])
        assertEquals(null, request.headers["X-API-Key"])
    }

    @Test
    fun bodylessPostSendsContentLengthZero() = runTest {
        server.enqueue(json(200, """{"success":true,"data":{"status":"up_to_date","ships":900}}"""))
        val result = CompanionApi(client()).syncReference(force = true)
        assertEquals("up_to_date", result.status)
        val request = server.takeRequest()
        assertEquals("POST", request.method)
        assertEquals("0", request.headers["Content-Length"])
        assertEquals("1", request.url.queryParameter("force"))
    }

    @Test
    fun unreachableServerIsANetworkError() = runTest {
        val url = server.url("/azurlane/").toString()
        server.close()
        val api = CompanionApi(ApiClient(connection = { ApiClient.Connection(url, token) }))
        expect<ApiException.Network> { api.health() }
    }

    @Test
    fun answersAtOnlyAcceptsTheApiEnvelope() = runTest {
        val client = client()
        val base = server.url("/azurlane/index.php").toString()

        server.enqueue(json(200, """{"success":true,"data":{"status":"ok"}}"""))
        assertTrue(client.answersAt(base))
        val request = server.takeRequest()
        assertEquals("/azurlane/index.php/api/health", request.url.encodedPath)
        assertEquals(null, request.headers["Authorization"])

        server.enqueue(MockResponse.Builder().code(404).body("<html>Not Found</html>").build())
        assertEquals(false, client.answersAt(base))
        // A 200 that isn't the API (e.g. a web server's index page) doesn't count.
        server.enqueue(MockResponse.Builder().code(200).body("<html>It works!</html>").build())
        assertEquals(false, client.answersAt(base))
        server.enqueue(json(200, """{"status":"ok"}"""))
        assertEquals(false, client.answersAt(base))
        assertEquals(false, client.answersAt("not a url"))

        server.close()
        assertEquals(false, client.answersAt(base))
    }
}
