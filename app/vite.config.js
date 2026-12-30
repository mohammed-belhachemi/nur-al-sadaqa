import { defineConfig } from "vite";
import react from "@vitejs/plugin-react";

// v17: two builds from one project.
//  BUILD_TARGET=app     -> dist/            (deployed to server/public/app/ + APK assets)
//  BUILD_TARGET=landing -> dist-landing/    (deployed to server/public/)
// Output is a classic IIFE script + external CSS (relative paths) so it
// satisfies CSP script-src 'self' (no inline script) AND runs on file://
// in the Android WebView (ES modules are CORS-blocked there).
const target = process.env.BUILD_TARGET === "landing" ? "landing" : "app";

export default defineConfig({
  plugins: [react()],
  base: "./",
  build: {
    outDir: target === "landing" ? "dist-landing" : "dist",
    emptyOutDir: true,
    assetsInlineLimit: 0,
    modulePreload: false,
    cssCodeSplit: false,
    chunkSizeWarningLimit: 900,
    rollupOptions: {
      input: target === "landing" ? "landing.html" : "index.html",
      output: {
        format: "iife",
        name: target === "landing" ? "NurLanding" : "NurApp",
        entryFileNames: "assets/" + target + "-[hash].js",
        chunkFileNames: "assets/" + target + "-[hash].js",
        assetFileNames: "assets/" + target + "-[hash][extname]",
      },
    },
  },
});
