import { defineConfig } from "vite";
import laravel from "laravel-vite-plugin";

/**
 * d3-transition agrega selection.transition() como efecto secundario al
 * importarse. Si el build lo trata como libre de efectos (pasó en
 * producción), Rollup lo descarta y el stepper de aprobación y el zoom del
 * diagrama fallan con "transition is not a function". Este plugin marca
 * esos módulos con efectos secundarios para que siempre se incluyan.
 */
const keepD3TransitionSideEffects = {
    name: "keep-d3-transition-side-effects",
    transform(code, id) {
        if (/[\\/]d3-transition[\\/]src[\\/](selection[\\/])?index\.js$/.test(id)) {
            return { code, map: null, moduleSideEffects: true };
        }
    },
};

export default defineConfig({
    plugins: [
        keepD3TransitionSideEffects,
        laravel({
            input: [
                "resources/css/order-pdf.css",
                "resources/css/app.css",
                "resources/css/home.css",
                "resources/js/app.js",
                "resources/js/video-player.js",
                "resources/js/flow-diagram.js",
                "resources/js/progress-approval.js",
                "resources/css/filament/admin/theme.css",
            ],
            refresh: true,
        }),
    ],
});
