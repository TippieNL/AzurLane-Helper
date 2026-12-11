package io.github.tippienl.alcompanion.data.api

import java.io.IOException
import java.net.ConnectException
import java.net.SocketTimeoutException
import java.net.UnknownHostException
import java.net.UnknownServiceException
import java.util.concurrent.TimeUnit
import javax.net.ssl.SSLException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import kotlinx.serialization.KSerializer
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import okhttp3.HttpUrl
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody
import okhttp3.RequestBody.Companion.toRequestBody

/** Everything that can go wrong talking to the backend, with a user-facing message. */
sealed class ApiException(message: String, cause: Throwable? = null) : Exception(message, cause) {
    /** URL or token missing / malformed. */
    class NotConfigured(message: String) : ApiException(message)

    /** The server could not be reached at all. */
    class Network(message: String, cause: Throwable? = null) : ApiException(message, cause)

    /** The server answered with an error (API envelope or plain HTTP error). */
    class Http(
        val status: Int,
        val code: String,
        message: String,
        val fieldErrors: Map<String, List<String>> = emptyMap(),
        val requestId: String? = null,
    ) : ApiException(message) {
        /** Field errors flattened to "field: message" lines for display. */
        val details: List<String>
            get() = fieldErrors.flatMap { (field, messages) -> messages.map { "$field: $it" } }
    }

    /** The response was not what the API documents. */
    class Protocol(message: String, cause: Throwable? = null) : ApiException(message, cause)
}

/** Raw success envelope: the "data" element and the optional "meta" object. */
data class Envelope(val data: JsonElement, val meta: JsonObject?)

/**
 * Thin JSON client for the Azur Lane Companion REST API.
 *
 * Every call reads the connection settings through [connection], so a URL or
 * token change in Settings takes effect on the next request.
 */
class ApiClient(
    private val connection: suspend () -> Connection,
    private val http: OkHttpClient = defaultHttpClient(),
) {
    data class Connection(val baseUrl: String, val token: String)

    val json: Json = JSON

    suspend fun get(path: String, query: Map<String, String?> = emptyMap(), auth: Boolean = true): Envelope =
        execute("GET", path, query, null, auth)

    /**
     * POST with a JSON body, or with an empty body (Content-Length: 0) when [body]
     * is null. Some endpoints treat any body as an upload, so "no body" must be empty.
     */
    suspend fun post(path: String, body: JsonElement? = null, query: Map<String, String?> = emptyMap()): Envelope =
        execute("POST", path, query, body?.toBody() ?: ByteArray(0).toRequestBody(null), true)

    suspend fun postRaw(path: String, bytes: ByteArray, contentType: String, query: Map<String, String?> = emptyMap()): Envelope =
        execute("POST", path, query, bytes.toRequestBody(contentType.toMediaType()), true)

    suspend fun put(path: String, body: JsonElement): Envelope =
        execute("PUT", path, emptyMap(), body.toBody(), true)

    suspend fun delete(path: String): Envelope =
        execute("DELETE", path, emptyMap(), null, true)

    /** Downloads a non-JSON resource (e.g. the backup file); returns the raw bytes. */
    suspend fun download(path: String, query: Map<String, String?> = emptyMap()): ByteArray = withContext(Dispatchers.IO) {
        val request = buildRequest("GET", path, query, null, true)
        call(request) { status, bytes ->
            if (status !in 200..299) throw errorFrom(status, bytes)
            bytes
        }
    }

    fun <T> decode(serializer: KSerializer<T>, element: JsonElement): T = try {
        json.decodeFromJsonElement(serializer, element)
    } catch (e: Exception) {
        throw ApiException.Protocol("Unexpected response from the backend: ${e.message}", e)
    }

    private suspend fun execute(
        method: String,
        path: String,
        query: Map<String, String?>,
        body: RequestBody?,
        auth: Boolean,
    ): Envelope = withContext(Dispatchers.IO) {
        val request = buildRequest(method, path, query, body, auth)
        call(request) { status, bytes ->
            if (status !in 200..299) throw errorFrom(status, bytes)
            val root = parseJson(bytes, status)
            if (root["success"]?.jsonPrimitive?.booleanOrNull != true) {
                throw ApiException.Protocol("The backend answered without a success flag.")
            }
            Envelope(root["data"] ?: JsonNull, root["meta"] as? JsonObject)
        }
    }

    private suspend fun buildRequest(
        method: String,
        path: String,
        query: Map<String, String?>,
        body: RequestBody?,
        auth: Boolean,
    ): Request {
        val conn = connection()
        val base = conn.baseUrl.trim().trimEnd('/')
        if (base.isEmpty()) throw ApiException.NotConfigured("Set the backend URL in Settings.")
        if (auth && conn.token.isBlank()) throw ApiException.NotConfigured("Set the API token in Settings.")

        val url: HttpUrl = "$base$path".toHttpUrlOrNull()
            ?: throw ApiException.NotConfigured("The backend URL \"$base\" is not a valid http(s) URL.")
        val withQuery = url.newBuilder().apply {
            query.forEach { (key, value) -> if (!value.isNullOrBlank()) addQueryParameter(key, value) }
        }.build()

        return Request.Builder()
            .url(withQuery)
            .method(method, body)
            .header("Accept", "application/json")
            .apply {
                if (auth) {
                    val token = conn.token.trim()
                    header("Authorization", "Bearer $token")
                    // Apache with PHP as CGI/FastCGI drops Authorization unless the backend's
                    // .htaccess passes it on, and some KSWEB setups ignore .htaccess. A custom
                    // header always reaches PHP; the backend accepts either.
                    header("X-API-Key", token)
                }
            }
            .build()
    }

    /**
     * True when [baseUrl]/api/health answers with the API's own success envelope.
     * Used to find a working URL when the saved one fails; sends no token.
     */
    suspend fun answersAt(baseUrl: String): Boolean = withContext(Dispatchers.IO) {
        val url = "${baseUrl.trim().trimEnd('/')}/api/health".toHttpUrlOrNull() ?: return@withContext false
        val request = Request.Builder().url(url).get().header("Accept", "application/json").build()
        try {
            http.newCall(request).execute().use { response ->
                response.code == 200 && runCatching {
                    json.parseToJsonElement(response.body.string())
                        .jsonObject["success"]?.jsonPrimitive?.booleanOrNull == true
                }.getOrDefault(false)
            }
        } catch (_: IOException) {
            false
        }
    }

    private fun <T> call(request: Request, handle: (Int, ByteArray) -> T): T {
        try {
            http.newCall(request).execute().use { response ->
                val bytes = response.body.bytes()
                return handle(response.code, bytes)
            }
        } catch (e: ApiException) {
            throw e
        } catch (e: UnknownServiceException) {
            // Android blocks plain HTTP except to the hosts allowed in network_security_config.xml.
            throw ApiException.Network(
                "Plain HTTP is only allowed to 127.0.0.1 / localhost. Use https:// for any other server.", e
            )
        } catch (e: UnknownHostException) {
            throw ApiException.Network("Unknown host \"${request.url.host}\". Check the backend URL.", e)
        } catch (e: ConnectException) {
            throw ApiException.Network(
                "Can't connect to ${request.url.host}:${request.url.port}. Is the web server (KSWEB) running?", e
            )
        } catch (e: SocketTimeoutException) {
            throw ApiException.Network("The backend did not answer in time.", e)
        } catch (e: SSLException) {
            throw ApiException.Network("HTTPS connection failed: ${e.message}", e)
        } catch (e: IOException) {
            throw ApiException.Network("Network error: ${e.message ?: e.javaClass.simpleName}", e)
        }
    }

    private fun parseJson(bytes: ByteArray, status: Int): JsonObject = try {
        json.parseToJsonElement(bytes.decodeToString()).jsonObject
    } catch (e: Exception) {
        throw ApiException.Protocol(
            "HTTP $status, but the response is not API JSON. Is the backend URL pointing at the API folder?", e
        )
    }

    /**
     * An error that didn't come from the API itself (web server page, PHP crash).
     * Shows what the server sent, because that usually names the real problem.
     */
    private fun nonApiError(status: Int, bytes: ByteArray): ApiException.Http {
        val excerpt = bodyExcerpt(bytes)
        val shown = if (excerpt.isEmpty()) "" else " The server said: \"$excerpt\""
        val message = when {
            status == 404 ->
                "HTTP 404: the API was not found at this URL. Check the backend URL (it should end with the API folder, e.g. /azurlane); " +
                    "Settings → Test connection also checks whether the web server is ignoring .htaccess.$shown"
            status == 411 -> "HTTP 411: the web server requires a Content-Length header.$shown"
            status in 500..599 && excerpt.isEmpty() ->
                "HTTP $status with an empty response: PHP stopped before the API could answer. Usual causes: " +
                    "a syntax error in config/config.php, PHP older than 8.0, or a broken web server rewrite rule. " +
                    "The web server's PHP error log names the file and line."
            status in 500..599 -> "HTTP $status from the web server, not from the API.$shown"
            else -> "HTTP $status from the web server (not an API response).$shown"
        }
        return ApiException.Http(status, "http_$status", message)
    }

    /** Builds the exception for a non-2xx response, using the API's error envelope when present. */
    private fun errorFrom(status: Int, bytes: ByteArray): ApiException {
        val error = runCatching {
            json.parseToJsonElement(bytes.decodeToString()).jsonObject["error"]?.jsonObject
        }.getOrNull()
            ?: return nonApiError(status, bytes)

        val fields = runCatching {
            error["details"]?.jsonObject?.get("fields")?.jsonObject?.mapValues { (_, v) ->
                v.jsonArray.mapNotNull { it.jsonPrimitive.contentOrNull }
            }
        }.getOrNull().orEmpty()

        return ApiException.Http(
            status = status,
            code = error["code"]?.jsonPrimitive?.contentOrNull ?: "http_$status",
            message = error["message"]?.jsonPrimitive?.contentOrNull ?: "HTTP $status",
            fieldErrors = fields,
            requestId = error["request_id"]?.jsonPrimitive?.contentOrNull,
        )
    }

    private fun JsonElement.toBody(): RequestBody =
        json.encodeToString(JsonElement.serializer(), this).toRequestBody(JSON_MEDIA)

    companion object {
        private val JSON_MEDIA = "application/json; charset=utf-8".toMediaType()

        /** First ~200 characters of a response as plain text (HTML tags removed). */
        fun bodyExcerpt(bytes: ByteArray, max: Int = 200): String {
            val text = bytes.copyOf(minOf(bytes.size, 8192)).decodeToString()
                .replace(Regex("(?is)<(script|style)[^>]*>.*?</\\1>"), " ")
                .replace(Regex("<[^>]*>"), " ")
                .replace("&nbsp;", " ").replace("&lt;", "<").replace("&gt;", ">").replace("&amp;", "&")
                .replace(Regex("\\s+"), " ")
                .trim()
            return if (text.length <= max) text else text.take(max).trimEnd() + "…"
        }

        val JSON = Json {
            ignoreUnknownKeys = true
            explicitNulls = false
            coerceInputValues = true
            isLenient = false
        }

        fun defaultHttpClient(): OkHttpClient = OkHttpClient.Builder()
            .connectTimeout(10, TimeUnit.SECONDS)
            // Imports and the reference download can take a while on a phone.
            .readTimeout(120, TimeUnit.SECONDS)
            .writeTimeout(60, TimeUnit.SECONDS)
            .build()
    }
}
