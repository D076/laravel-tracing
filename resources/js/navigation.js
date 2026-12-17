/**
 * Back through the browser history when the previous entry is a page of this
 * UI, to `fallback` otherwise.
 *
 * Vue Router records `history.state.back` only for navigations it made itself,
 * so it is null in a fresh tab, on a pasted or bookmarked link, and when the
 * visitor arrived from another page of the application. history.back() does
 * nothing in the first two cases and leaves the tracing UI in the third. Going
 * back when there is somewhere to go keeps the list's filters and page, which
 * live in its query string.
 */
export function backOr(router, fallback) {
    if (window.history.state?.back) {
        router.back()
    } else {
        router.push(fallback)
    }
}
