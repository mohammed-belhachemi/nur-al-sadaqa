// Post-build: make Vite output CSP-safe (script-src 'self') + file:// safe.
// Vite emits <script type="module" crossorigin src="./assets/x.js">; the bundle
// itself is IIFE, so rewrite the tag to a classic deferred script. Also:
//  app:     copy places.js next to dist/index.html (loaded before the bundle)
//  landing: rename landing.html -> index.html
import fs from "node:fs";
import path from "node:path";

const target = process.argv[2] === "landing" ? "landing" : "app";
const dir = target === "landing" ? "dist-landing" : "dist";
let htmlPath = path.join(dir, target === "landing" ? "landing.html" : "index.html");
let html = fs.readFileSync(htmlPath, "utf8");

html = html.replace(/<script type="module"[^>]*src="([^"]+)"[^>]*><\/script>/g,
  (m, src) => `<script defer src="${src.replace(/^\.\//, "")}"></script>`);
html = html.replace(/<link rel="stylesheet"[^>]*href="([^"]+)"[^>]*>/g,
  (m, href) => `<link rel="stylesheet" href="${href.replace(/^\.\//, "")}">`);

// JSON-LD is a non-executable data block (schema.org); allowed under CSP.
if (/<script(?![^>]*src=)(?![^>]*type="application\/ld\+json")[^>]*>/.test(html)) throw new Error("inline script remains in " + htmlPath);
if (/type="module"/.test(html)) throw new Error("module script remains in " + htmlPath);

const out = path.join(dir, "index.html");
fs.writeFileSync(out, html);
if (htmlPath !== out) fs.rmSync(htmlPath);
if (target === "app") { fs.copyFileSync("places.js", path.join(dir, "places.js")); fs.copyFileSync("quran.js", path.join(dir, "quran.js")); }
console.log(target, "dist ready:", out, html.length, "bytes");
