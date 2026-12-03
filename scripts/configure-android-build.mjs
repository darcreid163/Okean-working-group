import { readFile, writeFile } from "node:fs/promises";

const pkg = JSON.parse(await readFile("package.json", "utf8"));
const path = "android/app/build.gradle";
let gradle = await readFile(path, "utf8");
const versionCode = Number(process.env.ANDROID_VERSION_CODE || process.env.GITHUB_RUN_NUMBER || 1);
if (!Number.isSafeInteger(versionCode) || versionCode < 1) throw new Error("ANDROID_VERSION_CODE must be a positive integer");

gradle = gradle.replace(/versionCode\s+\d+/, "versionCode " + versionCode);
gradle = gradle.replace(/versionName\s+["'][^"']+["']/, 'versionName "' + pkg.version + '"');

const hasSigning = ["ANDROID_KEYSTORE_PATH", "ANDROID_KEYSTORE_PASSWORD", "ANDROID_KEY_ALIAS", "ANDROID_KEY_PASSWORD"]
  .every(key => Boolean(process.env[key]));

if (hasSigning) {
  const signing = "\n    signingConfigs {\n        release {\n            storeFile file(System.getenv(\"ANDROID_KEYSTORE_PATH\"))\n            storePassword System.getenv(\"ANDROID_KEYSTORE_PASSWORD\")\n            keyAlias System.getenv(\"ANDROID_KEY_ALIAS\")\n            keyPassword System.getenv(\"ANDROID_KEY_PASSWORD\")\n        }\n    }\n";
  if (!gradle.includes("signingConfigs {")) {
    gradle = gradle.replace(/android\s*\{/, match => match + signing);
  }
  if (!gradle.includes("signingConfig signingConfigs.release")) {
    gradle = gradle.replace(/buildTypes\s*\{\s*release\s*\{/, match => match + "\n            signingConfig signingConfigs.release");
  }
}

await writeFile(path, gradle);
console.log("Android Gradle configured (versionCode=" + versionCode + ", signedRelease=" + hasSigning + ")");
