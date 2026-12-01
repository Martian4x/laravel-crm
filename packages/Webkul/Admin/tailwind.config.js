/** @type {import('tailwindcss').Config} */
module.exports = {
    content: ["./src/Resources/**/*.blade.php", "./src/Resources/**/*.js"],

    theme: {
        container: {
            center: true,

            screens: {
                "4xl": "1920px",
            },

            padding: {
                DEFAULT: "16px",
            },
        },

        screens: {
            sm: "525px",
            md: "768px",
            lg: "1024px",
            xl: "1240px",
            "2xl": "1440px",
            "3xl": "1680px",
            "4xl": "1920px",
        },

        extend: {
            colors: {
                brandColor: "var(--brand-color)",
            },

            fontFamily: {
                /**
                 * AZIMIO 9.6.4: `['Inter']` on its own meant that a link
                 * too slow or too blocked to deliver the Google font fell
                 * all the way through to the browser default -- Times New
                 * Roman -- so the whole app rendered in a serif until the
                 * webfont arrived, if it ever did. `display=swap` makes
                 * that fallback the first thing a user sees.
                 *
                 * Roboto leads the fallbacks because the target device is
                 * a low-end Android, where it is already installed and is
                 * the closest match to Inter's metrics.
                 */
                inter: [
                    'Inter',
                    'Roboto',
                    'system-ui',
                    '-apple-system',
                    '"Segoe UI"',
                    '"Helvetica Neue"',
                    'Arial',
                    'sans-serif',
                ],
                icon: ['icomoon']
            }
        },
    },
    
    darkMode: 'class',

    plugins: [],

    safelist: [
        {
            pattern: /icon-/,
        }
    ]
};