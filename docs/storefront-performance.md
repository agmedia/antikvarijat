# Storefront performance diagnostics

`storage/logs/performance-YYYY-MM-DD.log` records HTTP requests taking at least
1,500 ms, queries taking at least 200 ms, or requests whose SQL total reaches
500 ms. Logs rotate daily and are retained for seven days.

- `application_ms`: time inside Laravel's global middleware stack, including
  session handling, capacity-guard waits, controller and view rendering.
- `sql_ms`, `query_count`, `max_query_ms`: completed database queries during that
  interval. The five slowest qualifying queries include a fingerprint and the
  application source location when available.
- `non_sql_ms`: remaining application time; this can include session locks,
  filesystem work, rendering and external services. It is not proof of CPU load.

Raw SQL, bindings, request bodies, query strings, client IPs, cookies and actual
route parameters are not logged. Fast requests are not logged. Logging failures
do not change the response. Console jobs are outside this HTTP measurement.

These timings exclude Apache/LSAPI queueing before Laravel, framework bootstrap,
response transfer, and work after the response. Ask hosting to add Apache request
duration (`%D`) and correlate its slow entries with application timestamps when
the browser is slow but application time is short. Application logs use
`Europe/Zagreb`; the hosting access log currently uses UTC.

Thresholds are configurable through `STOREFRONT_SLOW_REQUEST_MS`,
`STOREFRONT_SLOW_SQL_TOTAL_MS`, and `STOREFRONT_SLOW_QUERY_MS`. Set
`STOREFRONT_PERFORMANCE_LOG_ENABLED=false` and rebuild the configuration cache to
disable collection.

Public settings cache for 60 seconds and invalidate on Eloquent saves/deletes.
Direct SQL updates become visible after expiry. The browser shares concurrent
settings requests and reuses valid settings for up to 60 seconds in memory.
Only the public `list` / `list.*` keys of currency, geography, payments, shipping
and tax are returned. Credentials and integration configuration are excluded.

Biblos contextual author/publisher results cache for 60 seconds by parameters and
language; Vremeplov already has a 60-second contextual facet cache. Displayed facet
stock counts can therefore lag by up to a minute. Cart contents, checkout,
payment requests and server-side price/stock validation are not cached.

On `/pregled`, periodic cart refresh runs every 60 seconds while visible and
immediately when the tab becomes visible again. Its timer/listener are removed
when the component is destroyed. Other cart operations keep their existing flow.

Apache rejects the explicitly observed ElevenlabsCrawler, AhrefsBot, SemrushBot
and QlyzeBot user agents before PHP, in addition to the existing crawler rules.
This is a targeted reduction in crawler load, not protection against spoofed
user agents or a replacement for edge rate limiting. Search engines and payment
clients are not added to this block list.

Validation: run the targeted PHP feature tests and
`node tests/js/storefront-performance.cjs`; build the cart bundle in production
mode with `npm run build:cart`. Deploy source and its matching bundle together, then rebuild only the
caches already used by the installation. No database migrations are required.
Rollback is a revert of the performance commit followed by the same cache refresh.
