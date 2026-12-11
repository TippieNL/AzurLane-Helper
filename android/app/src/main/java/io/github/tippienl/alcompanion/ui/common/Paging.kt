package io.github.tippienl.alcompanion.ui.common

import io.github.tippienl.alcompanion.data.api.Page
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch

data class PagedState<T>(
    val items: List<T> = emptyList(),
    val total: Int = 0,
    val page: Int = 0,
    val totalPages: Int = 0,
    val loading: Boolean = true,
    val loadingMore: Boolean = false,
    val error: LoadState.Error? = null,
    val moreError: String? = null,
) {
    val canLoadMore: Boolean get() = page in 1 until totalPages && !loading && !loadingMore
}

/**
 * Loads a paginated API list page by page. [load] starts over (call it from
 * collectLatest so a newer filter cancels an older request); [loadMore]
 * appends the next page. Items are de-duplicated by [key] because rows can
 * shift between pages while the user scrolls.
 */
class PagedLoader<T, F>(
    private val scope: CoroutineScope,
    private val key: (T) -> Any,
    private val fetch: suspend (filter: F, page: Int) -> Page<T>,
) {
    private val _state = MutableStateFlow(PagedState<T>())
    val state: StateFlow<PagedState<T>> = _state.asStateFlow()

    private var filter: F? = null
    private var moreJob: Job? = null

    suspend fun load(filter: F) {
        moreJob?.cancel()
        this.filter = filter
        _state.update { it.copy(loading = true, error = null, moreError = null) }
        try {
            val page = fetch(filter, 1)
            _state.value = PagedState(
                items = page.items.distinctBy(key),
                total = page.pagination.total,
                page = 1,
                totalPages = page.pagination.totalPages,
                loading = false,
            )
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            _state.update { it.copy(loading = false, error = e.toErrorState()) }
        }
    }

    fun loadMore() {
        val filter = filter ?: return
        val current = _state.value
        if (!current.canLoadMore) return
        _state.update { it.copy(loadingMore = true, moreError = null) }
        moreJob = scope.launch {
            try {
                val page = fetch(filter, current.page + 1)
                _state.update {
                    it.copy(
                        items = (it.items + page.items).distinctBy(key),
                        total = page.pagination.total,
                        page = current.page + 1,
                        totalPages = page.pagination.totalPages,
                        loadingMore = false,
                    )
                }
            } catch (e: CancellationException) {
                _state.update { it.copy(loadingMore = false) }
                throw e
            } catch (e: Exception) {
                _state.update { it.copy(loadingMore = false, moreError = e.userMessage()) }
            }
        }
    }
}
