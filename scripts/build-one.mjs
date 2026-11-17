// Bygger uppladdningsmappen för one.com:  node scripts/build-one.mjs
//
// Resultat: dist-one/tidla/ med allt som ska ligga i mappen /tidla/ på servern:
//   index.html, manifest.json, assets/, css/, js/  (webbplatsen, med config.js inställd på servern)
//   api/                                           (PHP – utan config.php och utan lokal databas)
//   .htaccess                                      (cache-regler så att uppdateringar syns direkt)
//
// Webbplatsen på GitHub Pages påverkas inte: den har kvar js/config.js med BACKEND = "local".
// Starta lokalt mot den här mappen:  php -S 127.0.0.1:8089 -t dist-one/tidla  (kräver api/config.php i mappen)
import fs from "node:fs";
import path from "node:path";

const root = path.resolve(import.meta.dirname, "..");
const out = path.join(root, "dist-one", "tidla");

fs.rmSync(out, { recursive: true, force: true });
fs.mkdirSync(out, { recursive: true });

const copy = (from, to = from, filter) => fs.cpSync(path.join(root, from), path.join(out, to), { recursive: true, filter });

copy("index.html");
copy("manifest.json");
copy("assets");
copy("css");
copy("js");
// Serverkoden: aldrig hemligheter eller lokal data
copy("api", "api", (src) => {
  const rel = path.relative(path.join(root, "api"), src).replaceAll("\\", "/");
  if (rel === "config.php") return false;
  if (rel.startsWith("data/") && rel !== "data/.htaccess") return false;
  return true;
});

fs.writeFileSync(
  path.join(out, "js", "config.js"),
  `// Genererad av scripts/build-one.mjs – den riktiga versionen på servern.
export const BACKEND = "api";
export const DEMO_MODE = false;
`,
);

// Webbhotellet skickar annars inga cache-regler, och webbläsare (och Varnish hos one.com) gissar hur länge en fil gäller.
// no-cache = kontrollera mot servern vid varje laddning (snabbt, filerna är små och svaret blir 304 om inget ändrats).
// Då får alla den nya versionen direkt efter en uppdatering – utan att någon behöver tömma sin cache.
fs.writeFileSync(
  path.join(out, ".htaccess"),
  `# Genererad av scripts/build-one.mjs
AddDefaultCharset UTF-8
Options -Indexes

<IfModule mod_headers.c>
  <FilesMatch "[.](html|js|css|json|webmanifest)$">
    Header set Cache-Control "no-cache"
  </FilesMatch>
  <FilesMatch "[.](svg|png|ico|jpg|jpeg|webp|woff2?)$">
    Header set Cache-Control "public, max-age=86400"
  </FilesMatch>
</IfModule>
`,
);

// Ingen indexering av inloggningssidan
const indexFile = path.join(out, "index.html");
const indexHtml = fs.readFileSync(indexFile, "utf8");
if (!indexHtml.includes('name="robots"')) {
  fs.writeFileSync(indexFile, indexHtml.replace('<meta name="description"', '<meta name="robots" content="noindex, nofollow" />\n    <meta name="description"'));
}

const count = (dir) => fs.readdirSync(dir, { withFileTypes: true }).reduce((n, e) => n + (e.isDirectory() ? count(path.join(dir, e.name)) : 1), 0);
console.log(`Klart: ${path.relative(root, out)} (${count(out)} filer)`);
