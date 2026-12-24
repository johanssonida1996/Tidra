// Exportfiler (CSV för Excel): tidsunderlag och materialuttag.
// Rena funktioner – får data in, ger filnamn och innehåll tillbaka. Testas i tests/export.test.mjs.
import { toCSV } from "./csv.js";
import { placeOf } from "./place.js";

const STATUS = { draft: "Väntar på granskning", approved: "Godkänd", rejected: "Nekad" };
const BASIS = { day: "Bil per dag", km: "Bil per mil" };
const COMPENSATION = { pay: "Lön", leave: "Komptid" };

function lookups({ users, projects, customers, settings }) {
  const userById = new Map(users.map((u) => [u.id, u]));
  const projectById = new Map(projects.map((p) => [p.id, p]));
  const customerById = new Map(customers.map((c) => [c.id, c]));
  const typeById = new Map(settings.timeTypes.map((t) => [t.id, t]));
  const vehicleById = new Map(settings.vehicleTypes.map((v) => [v.id, v]));
  return { userById, projectById, customerById, typeById, vehicleById };
}

// Del av ett filnamn: "Erik Lind" → "erik-lind", "Brf Åkern" → "brf-akern"
export function filenamePart(text) {
  return String(text ?? "")
    .toLowerCase()
    .replace(/[åä]/g, "a")
    .replace(/ö/g, "o")
    .replace(/é/g, "e")
    .replace(/[^a-z0-9]+/g, "-")
    .replace(/^-+|-+$/g, "");
}

// suffix: filtren som gällde, t.ex. "-v39-erik-lind-godkanda"
function filename(prefix, month, suffix = "") {
  return `${prefix}-${month}${suffix}.csv`;
}

// Summaraderna gäller de exporterade raderna: en person när filtret (eller datat) bara har en, annars alla
function totalsLabel(entries, users) {
  const ids = new Set(entries.map((e) => e.userId));
  if (ids.size !== 1) return "Alla anställda";
  return users.find((u) => u.id === [...ids][0])?.name ?? "Alla anställda";
}

// Timmar per typ av tid, i samma ordning som i inställningarna
function sumPerType(entries, settings) {
  const order = new Map(settings.timeTypes.map((t, i) => [t.id, i]));
  const hours = new Map();
  for (const e of entries) hours.set(e.timeTypeId, (hours.get(e.timeTypeId) ?? 0) + e.hours);
  return [...hours.entries()]
    .sort(([a], [b]) => (order.get(a) ?? 999) - (order.get(b) ?? 999))
    .map(([id, total]) => ({ id, name: settings.timeTypes.find((t) => t.id === id)?.name ?? "Okänd typ", hours: Math.round(total * 100) / 100 }));
}

// Tidsunderlag – en rad per registrering
export function buildTimeCsv({ entries, users, projects, customers, settings, month, suffix = "" }) {
  const { userById, projectById, customerById, typeById, vehicleById } = lookups({ users, projects, customers, settings });
  const factor = settings.overtime?.factor ?? null;
  const header = [
    "Datum", "Anställd", "Anställningsnummer", "Kundnummer", "Kund", "Projektnummer", "Projekt",
    "Typ av tid", "Timmar", "Övertidsersättning", "Faktor",
    "Restid", "Restid debiteras", "Fordon", "Fordonsgrund", "Km", "Kr/mil", "Milersättning (kr)",
    "Kommentar", "Status",
  ];
  const rows = [...entries]
    .sort((a, b) => (a.date === b.date ? (userById.get(a.userId)?.name ?? "").localeCompare(userById.get(b.userId)?.name ?? "", "sv") : a.date < b.date ? -1 : 1))
    .map((e) => {
      const user = userById.get(e.userId);
      const { project, customer } = placeOf(e, (id) => projectById.get(id), (id) => customerById.get(id));
      const type = typeById.get(e.timeTypeId);
      const vehicle = vehicleById.get(e.vehicleTypeId);
      const overtime = type?.category === "overtime";
      const travel = e.travelHours || 0;
      const rate = vehicle && !vehicle.isCompanyCar && vehicle.ratePerMil !== null && vehicle.ratePerMil !== undefined ? vehicle.ratePerMil : null;
      // Milersättning = km / 10 (mil) × kr/mil, avrundat till öre. Firmabil ger ingen ersättning.
      const allowance = rate !== null && e.km ? Math.round((e.km / 10) * rate * 100) / 100 : "";
      return [
        e.date,
        user?.name ?? "",
        user?.employeeNo ?? "",
        customer?.customerNo ?? "",
        customer?.name ?? "",
        project?.projectNo ?? "",
        project?.name ?? "",
        type?.name ?? "",
        e.hours,
        overtime ? COMPENSATION[type.compensation] ?? "" : "",
        overtime && factor ? factor : "",
        travel || "",
        travel ? (e.travelBillable ? "Ja" : "Nej") : "",
        vehicle?.name ?? "",
        vehicle?.isCompanyCar ? BASIS[e.vehicleBasis] ?? "" : "",
        vehicle && e.km ? e.km : "",
        vehicle && vehicle.ratePerMil !== null && vehicle.ratePerMil !== undefined ? vehicle.ratePerMil : "",
        allowance,
        e.comment ?? "",
        STATUS[e.status] ?? e.status,
      ];
    });
  // Summa per typ under raderna – i kolumnerna Typ av tid och Timmar så att den lätt hittas i Excel
  const totals = sumPerType(entries, settings);
  if (totals.length) {
    const at = (typeCol, hoursCol, values) => header.map((_, i) => (i === 0 ? values[0] : i === 1 ? values[1] : i === typeCol ? values[2] : i === hoursCol ? values[3] : ""));
    const typeCol = header.indexOf("Typ av tid");
    const hoursCol = header.indexOf("Timmar");
    const who = totalsLabel(entries, users);
    rows.push([], at(typeCol, hoursCol, ["Summa per typ", "", "", ""]));
    for (const t of totals) rows.push(at(typeCol, hoursCol, ["", who, t.name, t.hours]));
    rows.push(at(typeCol, hoursCol, ["", who, "Totalt", Math.round(totals.reduce((a, t) => a + t.hours, 0) * 100) / 100]));
  }
  return { filename: filename("tidla-underlag", month, suffix), content: toCSV(header, rows) };
}

// Sammanfattning – timmar per datum, anställd och typ av tid, sedan summa per typ (arbete, föräldraledig …).
// Typerna kommer i samma ordning som i inställningarna.
export function summaryTable({ entries, users, settings }) {
  const userById = new Map(users.map((u) => [u.id, u]));
  const typeOrder = new Map(settings.timeTypes.map((t, i) => [t.id, i]));
  const typeName = (id) => settings.timeTypes.find((t) => t.id === id)?.name ?? "Okänd typ";
  const nameOf = (id) => userById.get(id)?.name ?? "Okänd anställd";
  const round = (n) => Math.round(n * 100) / 100;

  const groups = new Map(); // [datum, anställd, typ] → timmar
  for (const e of entries) {
    const key = JSON.stringify([e.date, e.userId, e.timeTypeId]);
    groups.set(key, (groups.get(key) ?? 0) + e.hours);
  }
  const data = [...groups.entries()]
    .map(([key, hours]) => ({ ...Object.fromEntries(["date", "userId", "typeId"].map((name, i) => [name, JSON.parse(key)[i]])), hours }))
    .sort((x, y) =>
      x.date < y.date ? -1 : x.date > y.date ? 1
        : nameOf(x.userId).localeCompare(nameOf(y.userId), "sv") || (typeOrder.get(x.typeId) ?? 999) - (typeOrder.get(y.typeId) ?? 999))
    .map((r) => ({ date: r.date, name: nameOf(r.userId), type: typeName(r.typeId), hours: round(r.hours) }));
  const totals = sumPerType(entries, settings);
  return { data, totals, total: round(totals.reduce((sum, t) => sum + t.hours, 0)) };
}

export function buildSummaryCsv({ entries, users, settings, month, suffix = "" }) {
  const { data, totals, total } = summaryTable({ entries, users, settings });
  const rows = data.map((r) => [r.date, r.name, r.type, r.hours]);
  if (totals.length) {
    const who = totalsLabel(entries, users);
    rows.push([], ["Summa per typ", "", "", ""]);
    for (const t of totals) rows.push(["", who, t.name, t.hours]);
    rows.push(["", who, "Totalt", total]);
  }
  return { filename: filename("tidla-summering", month, suffix), content: toCSV(["Datum", "Anställd", "Typ av tid", "Timmar"], rows) };
}

// Materialuttag – en rad per uttag
export function buildMaterialCsv({ materials, users, projects, customers, articles = [], month, suffix = "" }) {
  const userById = new Map(users.map((u) => [u.id, u]));
  const projectById = new Map(projects.map((p) => [p.id, p]));
  const customerById = new Map(customers.map((c) => [c.id, c]));
  const articleById = new Map(articles.map((a) => [a.id, a]));
  const header = [
    "Datum", "Anställd", "Kundnummer", "Kund", "Projektnummer", "Projekt",
    "Artikel", "Artikelnummer", "Antal", "Enhet", "Meddelande", "Status",
  ];
  const rows = [...materials]
    .sort((a, b) => (a.date === b.date ? a.createdAt - b.createdAt : a.date < b.date ? -1 : 1))
    .map((m) => {
      const { project, customer } = placeOf(m, (id) => projectById.get(id), (id) => customerById.get(id));
      return [
        m.date,
        userById.get(m.userId)?.name ?? "",
        customer?.customerNo ?? "",
        customer?.name ?? "",
        project?.projectNo ?? "",
        project?.name ?? "",
        m.name,
        articleById.get(m.articleId)?.articleNo ?? "",
        m.quantity,
        m.unit,
        m.message ?? "",
        m.handled ? "Klar" : "Ny",
      ];
    });
  return { filename: filename("tidla-material", month, suffix), content: toCSV(header, rows) };
}
