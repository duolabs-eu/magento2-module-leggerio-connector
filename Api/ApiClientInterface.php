<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Api;

use DuoLabs\LeggerioConnector\Model\ApiResult;

/**
 * Client of the Greenlight control API (/__gl/api/*).
 *
 * Implementations must never throw: failures are logged and reported through ApiResult.
 *
 * @api
 */
interface ApiClientInterface
{
    /**
     * POST /__gl/api/purge
     *
     * @param string[] $tags Cache tags
     * @param string[] $urls Exact URLs
     * @param bool $all Purge everything (tags and urls are then ignored)
     * @param bool|null $soft Overrides the "Soft Purge" configuration value when not null
     * @return ApiResult
     */
    public function purge(array $tags = [], array $urls = [], bool $all = false, ?bool $soft = null): ApiResult;

    /**
     * POST /__gl/api/warmup
     *
     * @param string[] $urls
     * @param string|null $sitemap
     * @return ApiResult
     */
    public function warmup(array $urls = [], ?string $sitemap = null): ApiResult;

    /**
     * GET /__gl/api/status
     *
     * @param int|null $timeout Seconds (connect and total); null = the default (3). Admin pages pass less (0.8.0).
     * @return ApiResult
     */
    public function status(?int $timeout = null): ApiResult;

    /**
     * POST /__gl/api/optimize (origin delivery)
     *
     * @param array<string,mixed> $payload {ref, url, html, tags?, devices?}
     * @return ApiResult 202 {accepted, sourceHash} | 200 {accepted: 0, ready: true, sourceHash}
     */
    public function optimize(array $payload): ApiResult;

    /**
     * GET /__gl/api/results?limit=N (origin delivery)
     *
     * @param int $limit
     * @return ApiResult {items: [...], commands: [...], more: bool}
     */
    public function results(int $limit = 20): ApiResult;

    /**
     * POST /__gl/api/results/ack (origin delivery)
     *
     * @param string[] $ids Result ids
     * @param string[] $commands Command ids
     * @param array<string, array<string, mixed>> $commandResults 0.9.0: outcome per command id (upload_assets)
     * @return ApiResult {acked, commands}
     */
    public function ack(array $ids, array $commands = [], array $commandResults = []): ApiResult;

    /**
     * PUT /__gl/api/assets (0.9.0): one file of the shop's pub/static, for the render only (upload_assets command)
     *
     * @param string $url The file's URL as the shop serves it (as the command listed it)
     * @param string $contentType
     * @param string $body File content
     * @return ApiResult 200/201 stored; 4xx refused (too large, type, not asked for)
     */
    public function uploadAsset(string $url, string $contentType, string $body): ApiResult;

    /**
     * POST /__gl/api/progress (origin delivery)
     *
     * @param array<string,mixed> $payload {pages, warmup, cache, module, licence, assets}
     * @return ApiResult 200 {lease} (204 without body is accepted too)
     */
    public function progress(array $payload): ApiResult;

    /**
     * GET /__gl/api/measurements?since=…&limit=N (DuoLabs_LeggerioReports)
     *
     * @param string|null $since ISO 8601 time; only measurements taken after it are returned
     * @param int $limit
     * @return ApiResult {items: [{id, url, device, variant, score, lcp, tbt, cls, bytes, requests, measuredAt}], more}
     */
    public function measurements(?string $since = null, int $limit = 500): ApiResult;

    /**
     * POST /__gl/api/measurements/request (DuoLabs_LeggerioReports)
     *
     * Sent only while the client consents to lab measurements (greenlight/field/measure_enabled, 0.8.0); otherwise a
     * failure with data {"error":"measure_consent_off","local":true} is returned without a request. The service answers
     * 409 {"error":"measure_consent_off"} when its own state says no.
     *
     * @param string[] $urls Pages to measure; empty = the service's own selection for the site
     * @return ApiResult 202 {accepted}
     */
    public function requestMeasurements(array $urls = []): ApiResult;

    /**
     * POST /__gl/api/consent {rum, measure, at} (0.8.0): the client changed its consent in this admin.
     *
     * 200 {consent: {rum, measure, at, source, by}, applied}: `consent` is the state in effect (applied false: a newer
     * change from the dashboard wins). 404 from a service without the consent API is not logged.
     *
     * @param bool $rum
     * @param bool $measure
     * @param string $at ISO 8601 UTC time of the change, whole seconds ("2026-12-10T14:05:00Z")
     * @param int|null $timeout Seconds (connect and total); null = the default (3)
     * @return ApiResult
     */
    public function consent(bool $rum, bool $measure, string $at, ?int $timeout = null): ApiResult;

    /**
     * GET /__gl/api/rum?since=YYYY-MM-DD (DuoLabs_LeggerioReports, field data)
     *
     * 404 {"error":"rum_off"}: the service does not collect field data; 402 {"error":"plan_required","feature":"rum"}:
     * not in the account's plan. Both are quiet states (not logged as warnings).
     *
     * @param string|null $since First day (UTC) to return; null or not a YYYY-MM-DD date = the whole 180 days
     * @return ApiResult {buckets: {lcp, inp, cls, ttfb}, rows: [{date, pageType, device, variant, group, sessions,
     *     views, lcp, inp, cls, ttfb}]}
     */
    public function rum(?string $since = null): ApiResult;

    /**
     * GET /__gl/api/benchmark (DuoLabs_LeggerioReports, Chrome UX Report of the shop and its competitors)
     *
     * 404 {"error":"benchmark_off"} and 402 {"error":"plan_required","feature":"benchmark"} are quiet states.
     *
     * @return ApiResult {items: [{origin, own, device, lcp, inp, cls, period, collectedAt}]}
     */
    public function benchmark(): ApiResult;
}
