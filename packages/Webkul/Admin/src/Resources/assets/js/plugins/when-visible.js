/**
 * AZIMIO 9.6.4: run a component's first fetch only once it is worth paying
 * for.
 *
 * The dashboard is the page every user lands on after signing in, and it
 * had eight panels each firing its own request in `mounted()`. On the
 * desktop layout four or five of those panels are on screen; on the phone
 * that most of our users carry, exactly one is. The other seven requests
 * still went out, each one costing a round trip on the link and a PHP
 * worker with its own set of reporting queries, for charts nobody had
 * scrolled to yet.
 *
 * `$whenVisible` waits until the component's own element is near the
 * viewport and then runs the callback once. `rootMargin` starts the fetch
 * 300px early so the data is usually there before the panel is, which
 * matters more on a slow link, not less.
 *
 * Two deliberate fallbacks, both of which reproduce exactly the old
 * behaviour rather than failing closed -- an unstyled or oddly rendered
 * panel must never mean a panel with no data:
 *
 *   - no `IntersectionObserver` (very old Android browsers), and
 *   - no element to observe, which happens when a component's template
 *     has several root nodes and Vue hands back a comment anchor instead.
 */
export default {
    install: (app) => {
        app.config.globalProperties.$whenVisible = function (callback) {
            const start = () => {
                /**
                 * A fragment root gives `$el` a comment or text anchor.
                 * Walk forward to the first real element; the panels all
                 * render a shimmer placeholder with a fixed height while
                 * loading, which is what gives the observer something of
                 * the right size to watch.
                 */
                let element = this.$el;

                while (element && element.nodeType !== 1) {
                    element = element.nextSibling;
                }

                if (! element || typeof IntersectionObserver === 'undefined') {
                    callback();

                    return;
                }

                const observer = new IntersectionObserver(
                    (entries) => {
                        if (! entries.some((entry) => entry.isIntersecting)) {
                            return;
                        }

                        observer.disconnect();

                        callback();
                    },
                    { rootMargin: '300px 0px' }
                );

                observer.observe(element);
            };

            this.$nextTick(start.bind(this));
        };
    },
};
