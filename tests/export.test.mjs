// Tester för exportfilerna. Körs med:  node tests/export.test.mjs
import assert from "node:assert/strict";
import { buildTimeCsv, buildSummaryCsv, buildMaterialCsv } from "../js/lib/export.js";

let passed = 0;
function test(name, fn) {
  try {
    fn();
    passed++;
    console.log(`  ✓ ${name}`);
  } catch (error) {
    console.error(`  ✗ ${name}`);
    console.error(error);
    process.exitCode = 1;
  }
}

const users = [
  { id: "u1", name: "Maja Medarbetare", employeeNo: "2" },
  { id: "u2", name: "Anna Admin", employeeNo: "1" },
];
const customers = [{ id: "c1", customerNo: "100", name: "Brf Almen" }];
const projects = [{ id: "p1", customerId: "c1", projectNo: "P-2041", name: "Takbyte; etapp 1" }];
const settings = {
  overtime: { mode: "both", factor: 1.5 },
  timeTypes: [
    { id: "normal", name: "Arbete", category: "work" },
    { id: "ot-lon", name: "Övertid – lön", category: "overtime", compensation: "pay" },
    { id: "ot-komp", name: "Övertid – komptid", category: "overtime", compensation: "leave" },
    { id: "vab", name: "VAB", category: "absence" },
  ],
  vehicleTypes: [
    { id: "firmabil", name: "Firmabil", isCompanyCar: true },
    { id: "privat-bil", name: "Privat bil", isCompanyCar: false, ratePerMil: 25 },
  ],
};
const entries = [
  { id: "e1", userId: "u1", date: "2026-09-24", hours: 7.5, projectId: "p1", timeTypeId: "normal", travelHours: 1, travelBillable: true, vehicleTypeId: "privat-bil", km: 34, comment: "=SUMMA(A1)", status: "approved" },
  { id: "e2", userId: "u1", date: "2026-09-24", hours: 2, projectId: "p1", timeTypeId: "ot-komp", travelHours: 0, vehicleTypeId: "firmabil", vehicleBasis: "day", km: 0, comment: "", status: "draft" },
  { id: "e3", userId: "u2", date: "2026-09-23", hours: 8, projectId: null, timeTypeId: "vab", travelHours: 0, vehicleTypeId: null, km: 0, comment: "", status: "rejected" },
];

console.log("Export");

test("tidsfil: rubriker, BOM, semikolon och filnamn", () => {
  const { filename, content } = buildTimeCsv({ entries, users, projects, customers, settings, month: "2026-09" });
  assert.equal(filename, "tidla-underlag-2026-09.csv");
  assert.ok(content.startsWith("﻿Datum;Anställd;Anställningsnummer;Kundnummer;Kund;Projektnummer;Projekt;Typ av tid;Timmar;"));
  // rubrik + 3 rader + "Summa per typ" + 3 typer + totalt
  assert.equal(content.split("\r\n").filter(Boolean).length, 9);
});

test("tidsfil: summa per typ under raderna, i kolumnerna Typ av tid och Timmar", () => {
  const lines = buildTimeCsv({ entries, users, projects, customers, settings, month: "2026-09" }).content.split("\r\n");
  assert.equal(lines[4], "");
  assert.ok(lines[5].startsWith("Summa per typ;"), lines[5]);
  assert.equal(lines[6], ";Alla anställda;;;;;;Arbete;7,5;;;;;;;;;;;");
  assert.equal(lines[8], ";Alla anställda;;;;;;VAB;8;;;;;;;;;;;");
  assert.equal(lines[9], ";Alla anställda;;;;;;Totalt;17,5;;;;;;;;;;;");
});

test("tidsfil: sorterad på datum, decimalkomma, restid och fordon", () => {
  const lines = buildTimeCsv({ entries, users, projects, customers, settings, month: "2026-09" }).content.split("\r\n");
  assert.ok(lines[1].startsWith("2026-09-23;Anna Admin;1;;;;;VAB;8;"), lines[1]);
  assert.ok(lines[2].startsWith('2026-09-24;Maja Medarbetare;2;100;Brf Almen;P-2041;"Takbyte; etapp 1";Arbete;7,5;;;1;Ja;Privat bil;;34;25;'), lines[2]);
  assert.ok(lines[2].endsWith(";'=SUMMA(A1);Godkänd"), "Formel ska skyddas och status stå i klartext");
  assert.ok(lines[2].includes(";34;25;85;"), `Milersättningen (34 km × 25 kr/mil = 85 kr) saknas: ${lines[2]}`);
  assert.ok(lines[3].includes(";Firmabil;Bil per dag;;;;"), "Firmabil ska inte ha någon milersättning");
  assert.ok(lines[3].includes(";Övertid – komptid;2;Komptid;1,5;;;Firmabil;Bil per dag;;;"), lines[3]);
  assert.ok(lines[3].endsWith(";Väntar på granskning"));
});

test("tidsfil: suffix för vecka", () => {
  assert.equal(buildTimeCsv({ entries: [], users, projects, customers, settings, month: "2026-09", suffix: "-v39" }).filename, "tidla-underlag-2026-09-v39.csv");
});

test("rader utan projekt (projekt avstängt) får kunden men tomma projektkolumner", () => {
  const direct = { ...entries[0], id: "e4", projectId: null, customerId: "c1", comment: "" };
  const lines = buildTimeCsv({ entries: [direct], users, projects, customers, settings, month: "2026-09" }).content.split("\r\n");
  assert.ok(lines[1].startsWith("2026-09-24;Maja Medarbetare;2;100;Brf Almen;;;Arbete;7,5;"), lines[1]);
  const material = buildMaterialCsv({
    materials: [{ id: "m2", userId: "u1", date: "2026-09-24", articleId: null, name: "Spik", unit: "kg", quantity: 1, projectId: null, customerId: "c1", message: "", handled: true, createdAt: 1 }],
    users, projects, customers, month: "2026-09",
  }).content.split("\r\n");
  assert.equal(material[1], "2026-09-24;Maja Medarbetare;100;Brf Almen;;;Spik;;1;kg;;Klar");
});

test("summering: timmar per datum, anställd och typ, sedan summa per typ", () => {
  const more = [...entries, { id: "e5", userId: "u1", date: "2026-09-24", hours: 8, projectId: "p1", timeTypeId: "normal", status: "approved" }];
  const { filename, content } = buildSummaryCsv({ entries: more, users, settings, month: "2026-09", suffix: "-godkanda" });
  assert.equal(filename, "tidla-summering-2026-09-godkanda.csv");
  assert.equal(
    content,
    ["﻿Datum;Anställd;Typ av tid;Timmar", "2026-09-23;Anna Admin;VAB;8", "2026-09-24;Maja Medarbetare;Arbete;15,5", "2026-09-24;Maja Medarbetare;Övertid – komptid;2", "",
      "Summa per typ;;;", ";Alla anställda;Arbete;15,5", ";Alla anställda;Övertid – komptid;2", ";Alla anställda;VAB;8", ";Alla anställda;Totalt;25,5", ""].join("\r\n"),
  );
});

test("summaraderna visar personens namn när filen bara gäller en person", () => {
  const one = entries.filter((e) => e.userId === "u1");
  const summary = buildSummaryCsv({ entries: one, users, settings, month: "2026-09" }).content;
  assert.ok(summary.includes(";Maja Medarbetare;Totalt;9,5") && !summary.includes("Alla anställda"), summary);
  const time = buildTimeCsv({ entries: one, users, projects, customers, settings, month: "2026-09" }).content;
  assert.ok(time.includes(";Maja Medarbetare;;;;;;Totalt;9,5;") && !time.includes("Alla anställda"), time);
  assert.ok(buildSummaryCsv({ entries, users, settings, month: "2026-09" }).content.includes(";Alla anställda;Totalt;"));
});

test("materialfil: kolumner, artikelnummer och status", () => {
  const { filename, content } = buildMaterialCsv({
    materials: [
      { id: "m1", userId: "u1", date: "2026-09-24", articleId: "a1", name: "Skruv", unit: "kg", quantity: 2.5, projectId: "p1", message: "Beställ mer", handled: false, createdAt: 1 },
    ],
    users, projects, customers,
    articles: [{ id: "a1", articleNo: "S-5" }],
    month: "2026-09",
  });
  assert.equal(filename, "tidla-material-2026-09.csv");
  const lines = content.split("\r\n");
  assert.equal(lines[0], "﻿Datum;Anställd;Kundnummer;Kund;Projektnummer;Projekt;Artikel;Artikelnummer;Antal;Enhet;Meddelande;Status");
  assert.equal(lines[1], '2026-09-24;Maja Medarbetare;100;Brf Almen;P-2041;"Takbyte; etapp 1";Skruv;S-5;2,5;kg;Beställ mer;Ny');
});

console.log(process.exitCode ? "\nNågot exporttest misslyckades." : `\nAlla ${passed} exporttester gick igenom.`);
