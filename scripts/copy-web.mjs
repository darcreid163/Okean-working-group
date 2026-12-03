import { mkdir, copyFile } from "node:fs/promises";
await mkdir("www/assets", { recursive: true });
await copyFile("index.html", "www/index.html");
await copyFile("manifest.webmanifest", "www/manifest.webmanifest");
await copyFile("sw.js", "www/sw.js");
await copyFile("assets/icon.svg", "www/assets/icon.svg");
console.log("Web assets copied to www/");
