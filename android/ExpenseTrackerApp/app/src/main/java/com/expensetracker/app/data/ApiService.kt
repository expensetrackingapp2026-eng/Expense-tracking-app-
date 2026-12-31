package com.expensetracker.app.data

import com.google.gson.GsonBuilder
import com.google.gson.JsonElement
import com.google.gson.JsonObject
import com.google.gson.JsonParser
import com.google.gson.reflect.TypeToken
import com.expensetracker.app.BuildConfig
import okhttp3.OkHttpClient
import retrofit2.Response
import retrofit2.Retrofit
import retrofit2.converter.gson.GsonConverterFactory
import retrofit2.http.Body
import retrofit2.http.GET
import retrofit2.http.POST
import retrofit2.http.Query
import retrofit2.http.QueryMap
import java.io.IOException
import java.lang.reflect.Type
import java.util.concurrent.TimeUnit

interface ApiService {
    @GET("index.php")
    suspend fun get(
        @Query("route") route: String,
        @QueryMap params: Map<String, String> = emptyMap(),
    ): Response<ApiEnvelope<JsonElement>>

    @POST("index.php")
    suspend fun post(
        @Query("route") route: String,
        @Body body: JsonObject = JsonObject(),
    ): Response<ApiEnvelope<JsonElement>>
}

class ApiException(
    val code: String?,
    message: String,
    val status: Int,
) : Exception(message)

object ApiClient {
    fun create(sessionManager: SessionManager): ApiService {
        val client = OkHttpClient.Builder()
            .connectTimeout(30, TimeUnit.SECONDS)
            .readTimeout(45, TimeUnit.SECONDS)
            .writeTimeout(45, TimeUnit.SECONDS)
            .addInterceptor { chain ->
                val request = chain.request()
                val route = request.url.queryParameter("route").orEmpty()
                val token = sessionManager.currentToken()
                val outgoing = if (token != null && route.isNotEmpty()) {
                    request.newBuilder().header("Authorization", "Bearer $token").build()
                } else {
                    request
                }
                val response = chain.proceed(outgoing)
                if (response.code == 401 && !route.startsWith("auth/")) {
                    sessionManager.handleUnauthorized()
                }
                response
            }
            .build()

        return Retrofit.Builder()
            .baseUrl(BuildConfig.API_BASE_URL)
            .client(client)
            .addConverterFactory(GsonConverterFactory.create(GsonBuilder().create()))
            .build()
            .create(ApiService::class.java)
    }
}

/**
 * Small Retrofit facade that unwraps the shared JSON envelope and converts
 * HTTP errors into readable [ApiException]s.
 */
class ApiExecutor(private val api: ApiService) {
    private val gson = GsonBuilder().create()

    suspend fun execute(
        route: String,
        method: String,
        body: Map<String, Any?>,
        params: Map<String, String>,
        type: Type,
    ): Any? {
        val response = if (method == "POST") api.post(route, gson.toJsonTree(body).asJsonObject) else api.get(route, params)
        if (!response.isSuccessful) {
            throw parseError(response)
        }
        val envelope = response.body() ?: throw ApiException("empty_response", "The server returned an empty response.", 500)
        if (!envelope.success) {
            throw ApiException(envelope.code, envelope.error ?: envelope.message ?: "Request failed.", response.code())
        }
        val element = envelope.data ?: return null
        return gson.fromJson(element, type)
    }

    private fun parseError(response: Response<*>): ApiException {
        val raw = runCatching { response.errorBody()?.string() }.getOrNull()
        var message = "Request failed (${response.code()}). Please try again."
        var code: String? = null
        if (!raw.isNullOrBlank()) {
            val obj = runCatching { JsonParser.parseString(raw).asJsonObject }.getOrNull()
            val serverMessage = obj?.get("error")?.takeIf { !it.isJsonNull }?.asString
            if (!serverMessage.isNullOrBlank()) message = serverMessage
            code = obj?.get("code")?.takeIf { !it.isJsonNull }?.asString
        }
        return ApiException(code, message, response.code())
    }

    inline fun <reified T> typeOf(): Type = object : TypeToken<T>() {}.type

    suspend inline fun <reified T> getReq(route: String, params: Map<String, String> = emptyMap()): T {
        @Suppress("UNCHECKED_CAST")
        return execute(route, "GET", emptyMap(), params, typeOf<T>()) as T
    }

    suspend inline fun <reified T> postReq(route: String, body: Map<String, Any?>): T {
        @Suppress("UNCHECKED_CAST")
        return execute(route, "POST", body, emptyMap(), typeOf<T>()) as T
    }
}

fun isNetworkError(error: Throwable): Boolean = error is IOException
