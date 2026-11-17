// Inställningar för hela appen.
//
// BACKEND: var datan sparas.
//   "local" – i webbläsaren (localStorage). Testversionen på GitHub Pages och testerna.
//   "api"   – på servern (PHP/MySQL, mappen api/). Den riktiga versionen på one.com.
// DEMO_MODE: testversionen. Visar växeln Logga in / Skapa konto och en rad överst om att allt sparas i
// webbläsaren, med knappen Byt företag. Sätt till false i den riktiga versionen – där startar Tidla alltid tomt.
//
// Den här filen är testversionens. Servernpaketet (scripts/build-one.mjs) skriver över den med
// BACKEND = "api" och DEMO_MODE = false, så att GitHub Pages inte påverkas.
export const BACKEND = "local";
export const DEMO_MODE = true;
