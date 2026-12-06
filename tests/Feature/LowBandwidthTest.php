<?php

/**
 * Phase 9.6.4 — the low-bandwidth audit.
 *
 * Most of our users open this CRM on a phone, on a Tanzanian mobile link,
 * paying for every byte out of a data bundle. The audit measured the
 * dashboard at roughly 1.1 MB on a cold load, and found the bulk of it
 * avoidable twice over: nginx was compressing the HTML and nothing else,
 * and three separate foreign hosts had to answer before the page could
 * finish drawing.
 *
 * The compression and caching half of the fix lives in nginx and is not
 * testable from here. These tests hold the other half in place: the app's
 * own pages must not reach out to a CDN for something that already ships
 * in node_modules. That is the part an upstream merge can quietly undo,
 * because every one of these CDN references came from upstream in the
 * first place.
 *
 * Google Fonts is the one allowed exception and is named explicitly, so
 * that if it is ever self-hosted this test is what tells you to tighten
 * the list.
 */
$adminViews = __DIR__.'/../../packages/Webkul/Admin/src/Resources/views';

$adminAssets = __DIR__.'/../../packages/Webkul/Admin/src/Resources/assets';

/**
 * Every http(s) host a file refers to.
 */
function lbHosts(string $path): array
{
    preg_match_all('~https?://([a-z0-9.-]+)~i', (string) file_get_contents($path), $matches);

    return array_values(array_unique($matches[1]));
}

it('loads the dashboard without reaching any foreign host', function () use ($adminViews) {
    /**
     * The dashboard is the page every user lands on after signing in, so
     * it sets the first impression of how fast the app is. It used to pull
     * the Chart.js funnel plugin from cdn.jsdelivr.net — 52 KB that this
     * package already has in node_modules.
     */
    expect(lbHosts($adminViews.'/dashboard/index.blade.php'))->toBe([]);
});

it('keeps the admin layout down to the one documented external host', function () use ($adminViews) {
    expect(lbHosts($adminViews.'/components/layouts/index.blade.php'))
        ->toEqualCanonicalizing(['fonts.googleapis.com', 'fonts.gstatic.com']);
});

it('asks for no webfont at all on the pages a signed-out visitor sees', function () use ($adminViews) {
    /**
     * Found by checking the deployed login page rather than the source:
     * the anonymous layout fetched Poppins and DM Serif Display, two
     * blocking stylesheets that then pulled woff2 files from a second
     * host — for families nothing in this app has ever named. No
     * `font-poppins` class, no `font-family` mentioning them, and a
     * `<body>` with no font class at all, so these pages always rendered
     * in Tailwind's default sans stack and the downloads were discarded.
     *
     * This layout is login, register, forgot and reset password, the
     * legal pages and the verification notice — everything a prospective
     * customer loads before they are ever inside the app, and the one
     * page guaranteed to be a cold cache.
     */
    expect(lbHosts($adminViews.'/components/layouts/anonymous.blade.php'))->toBe([]);
});

it('asks for no webfont on a public web form either', function () {
    /**
     * Same two unused families, on the one page in this app a stranger
     * loads on their own data bundle.
     */
    $layout = __DIR__.'/../../packages/Webkul/WebForm/src/Resources/views/components/layouts/index.blade.php';

    expect(lbHosts($layout))->toBe([]);
});

it('opens the connection to the font host before the stylesheet asks for it', function () use ($adminViews) {
    /**
     * Without preconnect the browser only discovers it needs
     * fonts.gstatic.com after it has fetched and parsed the stylesheet
     * from fonts.googleapis.com — two cold handshakes in series, roughly
     * half a second of first text paint on a mobile link.
     */
    $layout = file_get_contents($adminViews.'/components/layouts/index.blade.php');

    expect($layout)->toContain('rel="preconnect"')
        ->and($layout)->toContain('href="https://fonts.gstatic.com"')
        ->and($layout)->toContain('crossorigin');
});

it('asks the font host only for the weights the app uses', function () use ($adminViews) {
    $layout = file_get_contents($adminViews.'/components/layouts/index.blade.php');

    expect($layout)->toContain('Inter:wght@300..700')
        ->and($layout)->not->toContain('wght@100..900');
});

it('falls back to a font the phone already has', function () {
    /**
     * `inter: ['Inter']` on its own fell through to the browser default —
     * a serif — for as long as the webfont took to arrive, or forever if
     * it never did. Roboto leads the fallbacks because the target device
     * is a low-end Android, where it is already installed.
     */
    $config = file_get_contents(__DIR__.'/../../packages/Webkul/Admin/tailwind.config.js');

    expect($config)->toContain("'Roboto'")
        ->and($config)->toContain("'sans-serif'");
});

it('bundles the date picker theme instead of fetching it from a dead CDN', function () use ($adminAssets) {
    /**
     * npmcdn.com is a legacy redirect to unpkg.com. Every page rendered in
     * dark mode fetched 19 KB of flatpickr theme from it, and the day it
     * stops answering, every date picker in the app silently loses its
     * styling.
     */
    $plugin = file_get_contents($adminAssets.'/js/plugins/flatpickr.js');

    /**
     * The host, not the word: the comment in that file names npmcdn.com
     * so the next reader knows why the import is there.
     */
    expect($plugin)->toContain('flatpickr/dist/themes/dark.css?inline')
        ->and(lbHosts($adminAssets.'/js/plugins/flatpickr.js'))->toBe([]);
});

it('bundles charting from node_modules rather than a CDN tag', function () use ($adminAssets) {
    /**
     * This also closed a three-way version drift: a vendored Chart.js
     * 4.4.0 pasted into the source tree, a CDN tag pinned at funnel 4.2.1,
     * and 4.2.5 actually installed.
     */
    $chart = file_get_contents($adminAssets.'/js/chart.js');

    expect($chart)->toContain("from 'chart.js'")
        ->and($chart)->toContain("from 'chartjs-chart-funnel'")
        ->and($chart)->toContain('FunnelController')
        ->and(lbHosts($adminAssets.'/js/chart.js'))->toBe([]);
});

it('declares every charting package it imports', function () {
    /**
     * chart.js was only present as a transitive dependency of the funnel
     * plugin. Importing it directly while relying on someone else's
     * dependency tree to provide it is how a build breaks on a machine
     * that is not this one.
     */
    $package = json_decode((string) file_get_contents(
        __DIR__.'/../../packages/Webkul/Admin/package.json'
    ), true);

    expect($package['dependencies'])->toHaveKey('chart.js')
        ->and($package['dependencies'])->toHaveKey('chartjs-chart-funnel');
});

it('defers every dashboard panel until it is near the viewport', function () use ($adminViews) {
    /**
     * Eight panels each fired their own request in mounted(). On a phone
     * exactly one of them is on screen; the other seven cost a round trip
     * on the link and a PHP worker running reporting queries for a chart
     * nobody had scrolled to.
     */
    $panels = glob($adminViews.'/dashboard/index/*.blade.php');

    expect($panels)->toHaveCount(8);

    foreach ($panels as $panel) {
        $source = file_get_contents($panel);

        expect($source)->toContain('$whenVisible')
            ->and($source)->not->toContain('this.getStats({});');
    }
});

it('gives a lazily loaded panel the date range the user actually chose', function () use ($adminViews) {
    /**
     * The trap in deferring the fetch: change the date range, then scroll
     * down to a panel that had not loaded yet, and it would ask for the
     * default range instead of the chosen one. Each panel remembers the
     * last filters it was told about.
     */
    foreach (glob($adminViews.'/dashboard/index/*.blade.php') as $panel) {
        $source = file_get_contents($panel);

        expect($source)->toContain('this.$whenVisible(() => this.getStats(this.filters));')
            ->and($source)->toContain('this.filters = filters;');
    }
});

it('falls back to loading immediately where the browser cannot observe', function () use ($adminAssets) {
    /**
     * A panel with no data is a worse failure than a panel that loaded too
     * eagerly, so every path that cannot defer must still fetch: no
     * IntersectionObserver on a very old Android browser, and no element
     * to watch because the component rendered a fragment and Vue handed
     * back a comment anchor.
     */
    $plugin = file_get_contents($adminAssets.'/js/plugins/when-visible.js');

    expect($plugin)->toContain('IntersectionObserver')
        ->and($plugin)->toContain('nodeType !== 1')
        ->and($plugin)->toContain('rootMargin');
});

it('ships a built chart bundle that matches the source', function () {
    /**
     * The build output is committed, so a source change that is never
     * rebuilt ships as a no-op. This catches the chart entry specifically,
     * because that is the one whose contents changed completely.
     */
    $manifest = json_decode((string) file_get_contents(
        __DIR__.'/../../public/admin/build/manifest.json'
    ), true);

    expect($manifest)->toHaveKey('src/Resources/assets/js/chart.js');

    $built = __DIR__.'/../../public/admin/build/'.$manifest['src/Resources/assets/js/chart.js']['file'];

    expect(file_exists($built))->toBeTrue()
        ->and(file_get_contents($built))->not->toContain('jsdelivr');
});
