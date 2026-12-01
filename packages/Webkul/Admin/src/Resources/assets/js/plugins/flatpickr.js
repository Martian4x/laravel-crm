import Flatpickr from "flatpickr";
import "flatpickr/dist/flatpickr.css";
import darkTheme from "flatpickr/dist/themes/dark.css?inline";
import { Spanish } from "flatpickr/dist/l10n/es.js";
import { Arabic } from "flatpickr/dist/l10n/ar.js";
import { Persian } from "flatpickr/dist/l10n/fa.js";
import { Turkish } from "flatpickr/dist/l10n/tr.js";

export default {
    install: (app) => {
        window.Flatpickr = Flatpickr;

        const setLocaleFromLang = () => {
            const lang = document.documentElement.lang || "en";

            const localeMap = {
                es: Spanish,
                ar: Arabic,
                fa: Persian,
                tr: Turkish
            };

            const locale = localeMap[lang] || null;

            if (locale) {
                window.Flatpickr.localize(locale);
            }
        };

        setLocaleFromLang();

        /**
         * AZIMIO 9.6.4: the dark theme used to be fetched from
         * `npmcdn.com` the moment a page rendered in dark mode -- a DNS
         * lookup, a TLS handshake and a round trip to a foreign host, on
         * every page load, for 19 KB that ships in this package's own
         * `node_modules`. It is bundled now, so switching the theme costs
         * nothing over the wire and works with no internet at all.
         *
         * npmcdn.com is also a legacy redirect to unpkg.com that nobody
         * maintains; when it eventually stops answering, every date picker
         * in the app would have silently lost its dark styling.
         */
        const changeTheme = (theme) => {
            document.getElementById('flatpickr')?.remove();

            if (theme === 'light') {
                return;
            }

            const styleElement = document.createElement('style');

            styleElement.id = 'flatpickr';
            styleElement.textContent = darkTheme;

            document.head.appendChild(styleElement);
        };

        const currentTheme = document.documentElement.classList.contains("dark")
            ? "dark"
            : "light";

        changeTheme(currentTheme);

        window.emitter.on("change-theme", (theme) => changeTheme(theme));
    },
};
