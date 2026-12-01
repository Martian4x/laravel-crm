import Flatpickr from "flatpickr";
import "flatpickr/dist/flatpickr.css";
import darkTheme from "flatpickr/dist/themes/dark.css?inline";

export default {
    install: (app) => {
        window.Flatpickr = Flatpickr;

        /**
         * AZIMIO 9.6.4: a public web form is the one page in this app a
         * stranger loads on their own data bundle, so the dark theme no
         * longer comes from `npmcdn.com`. It is bundled from this
         * package's own `node_modules` instead -- no foreign host, no
         * extra handshake, and nothing to break when that legacy CDN
         * stops answering.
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

        app.config.globalProperties.$emitter.on("change-theme", (theme) => {
            changeTheme(theme);
        });
    },
};
