/**
 * Charting for the dashboard and the report screens.
 *
 * AZIMIO 9.6.4: this file used to be a vendored, already-minified copy of
 * Chart.js 4.4.0 pasted into the source tree, and the dashboard then pulled
 * the funnel plugin separately from `cdn.jsdelivr.net` on every load. That
 * cost a DNS lookup, a TLS handshake and a round trip to a foreign host
 * before the first chart could draw — on a Tanzanian mobile link, the most
 * expensive 52 KB on the page.
 *
 * Both now come from the `node_modules` copies this package already
 * depends on, bundled and hashed by Vite like everything else, so they are
 * served from the same warm connection as the rest of the app and are
 * cacheable for a year.
 *
 * It also closes a version drift: the vendored core said 4.4.0 while the
 * CDN tag pinned the plugin at 4.2.1, and `package.json` had 4.2.5
 * installed. Whatever was tested locally was not what production ran.
 *
 * `registerables` is the whole Chart.js kit — controllers, elements,
 * scales, plugins. The vendored UMD build registered everything by
 * default, so registering it all here keeps behaviour identical; the five
 * `new Chart(...)` call sites in this package ask for bar, line, doughnut
 * and funnel.
 */

import { Chart, registerables } from 'chart.js';
import { FunnelController, TrapezoidElement } from 'chartjs-chart-funnel';

Chart.register(...registerables, FunnelController, TrapezoidElement);

/**
 * The blade components call a bare `new Chart(...)` from inline scripts,
 * which is not module scope, so the constructor has to be global. The
 * vendored UMD build did this itself.
 */
window.Chart = Chart;
