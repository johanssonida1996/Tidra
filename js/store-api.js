// ==========================================================================
// Tidla – datalager mot servern (PHP/MySQL på one.com).
//
// Samma funktionsnamn, argument, returvärden och StoreError-koder som store-local.js, så att vyerna
// inte märker skillnaden. All behörighet och alla affärsregler kontrolleras på servern (api/) –
// här görs bara anropen och felen översätts till StoreError.
//
// STATUS: allt är flyttat till servern utom säkerhetskopia (exportBackup/importBackup) och "töm allt" (resetAllData).
// På servern tar man kopior av databasen (phpMyAdmin) i stället.
// ==========================================================================

import { StoreError } from "./store-local.js";

// Sökvägen till API:et, relativt sidan (så att appen fungerar i en undermapp som /tidla/)
const API = "api/index.php";

const listeners = new Set();

export function onChange(listener) {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

// Inställningarna läses vid varje sidbyte – de sparas kort här och glöms när något ändras
const SETTINGS_TTL = 15_000;
let settingsCache = null;

function emitChange(name) {
  if (name === "settings" || name === "*") settingsCache = null;
  listeners.forEach((listener) => {
    try {
      listener(name);
    } catch (error) {
      console.error(error);
    }
  });
}

function query(params) {
  const search = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && value !== null) search.set(key, String(value));
  }
  return search.toString();
}

// body: JSON. form: FormData (filuppladdning – webbläsaren sätter Content-Type). blob: svaret är en fil.
async function request(method, route, { body, form, params, blob = false } = {}) {
  const url = `${API}?${query({ r: route, ...params })}`;
  let response;
  try {
    response = await fetch(url, {
      method,
      credentials: "same-origin",
      headers: { "X-Tidla": "1", ...(body !== undefined ? { "Content-Type": "application/json" } : {}) },
      body: form ?? (body !== undefined ? JSON.stringify(body) : undefined),
    });
  } catch {
    throw new StoreError("storage", "Det gick inte att nå servern. Kontrollera internetanslutningen och försök igen.");
  }
  if (blob && response.ok) {
    const name = response.headers.get("X-Document-Name");
    return { blob: await response.blob(), type: response.headers.get("Content-Type") ?? "", name: name ? decodeURIComponent(name) : "" };
  }
  let data = null;
  try {
    data = await response.json();
  } catch {
    /* Svaret var inte JSON – t.ex. ett serverfel från webbhotellet */
  }
  if (!response.ok) {
    if (data?.code) throw new StoreError(data.code, data.message ?? "Något gick fel.", data.fields ?? {});
    throw new StoreError("storage", "Servern svarade med ett fel. Försök igen om en stund.");
  }
  return data;
}

const enc = encodeURIComponent;

/* ---------- Start ---------- */

export async function init() {
  /* Inget att förbereda – servern äger datan och dess version */
}

/* ---------- Första start och inloggning ---------- */

export async function needsSetup() {
  return (await request("GET", "setup")).needsSetup;
}

export async function setupRequiresCode() {
  return Boolean((await request("GET", "setup")).requiresCode);
}

export async function completeSetup({ companyName, orgNumber, workWeek, admin = {}, setupCode }) {
  const user = await request("POST", "setup", { body: { companyName, orgNumber, workWeek, admin, setupCode } });
  emitChange("settings");
  emitChange("users");
  return user;
}

export async function getSession() {
  return request("GET", "session");
}

export async function login(email, password, remember = false) {
  settingsCache = null;
  return request("POST", "login", { body: { email, password, remember } });
}

export async function logout() {
  settingsCache = null;
  await request("POST", "logout", { body: {} });
}

export async function changePassword({ currentPassword, newPassword }) {
  const user = await request("POST", "password", { body: { currentPassword, newPassword } });
  emitChange("users");
  return user;
}

/* ---------- Inställningar ---------- */

export async function getSettings() {
  if (settingsCache && Date.now() - settingsCache.at < SETTINGS_TTL) return structuredClone(settingsCache.value);
  const value = await request("GET", "settings");
  settingsCache = { at: Date.now(), value };
  return structuredClone(value);
}

export async function saveSettings(patch) {
  const settings = await request("PATCH", "settings", { body: patch });
  emitChange("settings");
  return settings;
}

export async function saveTimeType({ id, name, hidden = false, category = "absence" }) {
  const types = await request(id ? "PUT" : "POST", id ? `time-types/${enc(id)}` : "time-types", {
    body: { name, hidden, category },
  });
  emitChange("settings");
  return types;
}

export async function saveVehicleType({ id, name, ratePerMil = null, hidden = false }) {
  const types = await request(id ? "PUT" : "POST", id ? `vehicle-types/${enc(id)}` : "vehicle-types", {
    body: { name, ratePerMil, hidden },
  });
  emitChange("settings");
  return types;
}

export async function saveVehicleRates(rates) {
  const types = await request("PUT", "vehicle-types/rates", { body: rates ?? {} });
  emitChange("settings");
  return types;
}

export async function confirmVehicleRates() {
  const types = await request("POST", "vehicle-types/rates/confirm", { body: {} });
  emitChange("settings");
  return types;
}

/* ---------- Anställda ---------- */

export async function listUsers({ includeInactive = true } = {}) {
  return request("GET", "users", { params: { includeInactive: includeInactive ? 1 : 0 } });
}

export async function getUser(id) {
  return request("GET", `users/${enc(id)}`);
}

export async function saveUser(data) {
  const result = await request(data.id ? "PUT" : "POST", data.id ? `users/${enc(data.id)}` : "users", { body: data });
  emitChange("users");
  return result;
}

export async function setUserStatus(id, status) {
  const user = await request("POST", `users/${enc(id)}/status`, { body: { status } });
  emitChange("users");
  return user;
}

export async function resetPassword(id) {
  const result = await request("POST", `users/${enc(id)}/reset-password`, { body: {} });
  emitChange("users");
  return result;
}

export async function deleteUser(id) {
  await request("DELETE", `users/${enc(id)}`);
  emitChange("users");
}

export async function getScheduledHours(date, userId) {
  return (await request("GET", `users/${enc(userId ?? "me")}/schedule`, { params: { date } })).hours;
}

export async function getWorkWeek(userId) {
  return (await request("GET", `users/${enc(userId ?? "me")}/schedule`)).week;
}

/* ---------- Kunder ---------- */

export async function listCustomers({ includeArchived = false } = {}) {
  return request("GET", "customers", { params: { includeArchived: includeArchived ? 1 : 0 } });
}

export async function saveCustomer(data) {
  const customer = await request(data.id ? "PUT" : "POST", data.id ? `customers/${enc(data.id)}` : "customers", { body: data });
  emitChange("customers");
  return customer;
}

export async function setCustomerArchived(id, archived) {
  const customer = await request("POST", `customers/${enc(id)}/archived`, { body: { archived: Boolean(archived) } });
  emitChange("customers");
  return customer;
}

export async function deleteCustomer(id) {
  await request("DELETE", `customers/${enc(id)}`);
  emitChange("customers");
}

/* ---------- Projekt ---------- */

export async function listProjects({ customerId, status, includeArchived = false, selectableOnly = false, q } = {}) {
  return request("GET", "projects", {
    params: {
      customerId,
      status,
      q: q || undefined,
      includeArchived: includeArchived ? 1 : 0,
      selectableOnly: selectableOnly ? 1 : 0,
    },
  });
}

export async function saveProject(data) {
  const project = await request(data.id ? "PUT" : "POST", data.id ? `projects/${enc(data.id)}` : "projects", { body: data });
  emitChange("projects");
  return project;
}

export async function getProjectHours(projectId) {
  return request("GET", `projects/${enc(projectId)}/hours`);
}

export async function setProjectStatus(id, status) {
  const project = await request("POST", `projects/${enc(id)}/status`, { body: { status } });
  emitChange("projects");
  return project;
}

export async function setProjectArchived(id, archived) {
  const project = await request("POST", `projects/${enc(id)}/archived`, { body: { archived: Boolean(archived) } });
  emitChange("projects");
  return project;
}

export async function deleteProject(id) {
  await request("DELETE", `projects/${enc(id)}`);
  emitChange("projects");
}

/* ---------- Tidrader ---------- */

const list = (value) => (Array.isArray(value) ? value.join(",") : value);

// Filter: userId, userIds, date, month, from, to, status, customerId, projectId, timeTypeId, category, kind
export async function listEntries(filter = {}) {
  const { userIds, status, category, ...rest } = filter;
  return request("GET", "entries", { params: { ...rest, userIds: list(userIds), status: list(status), category: list(category) } });
}

export async function getLastEntryBefore(date, userId) {
  return request("GET", "entries/last-before", { params: { date, userId } });
}

export async function saveEntry(data) {
  const entry = await request(data.id ? "PUT" : "POST", data.id ? `entries/${enc(data.id)}` : "entries", { body: data });
  emitChange("entries");
  return entry;
}

export async function saveAbsenceRange({ from, to, timeTypeId, comment = "", userId }) {
  const result = await request("POST", "entries/absence", { body: { from, to, timeTypeId, comment, userId } });
  emitChange("entries");
  return result;
}

export async function deleteEntry(id) {
  await request("DELETE", `entries/${enc(id)}`);
  emitChange("entries");
}

export async function approveEntries(ids) {
  const { count } = await request("POST", "entries/approve", { body: { ids } });
  emitChange("entries");
  return count;
}

export async function rejectEntries(ids, reason) {
  const { count } = await request("POST", "entries/reject", { body: { ids, reason } });
  emitChange("entries");
  return count;
}

/* ---------- Månadslås ---------- */

export async function listMonthLocks({ month, userId } = {}) {
  return request("GET", "month-locks", { params: { month, userId } });
}

export async function lockMonth(userId, month) {
  const lock = await request("POST", `month-locks/${enc(userId)}/${enc(month)}`, { body: {} });
  emitChange("monthLocks");
  return lock;
}

export async function unlockMonth(userId, month) {
  await request("DELETE", `month-locks/${enc(userId)}/${enc(month)}`);
  emitChange("monthLocks");
}

/* ---------- Projektdokument ---------- */

// files: File-objekt från ett <input type="file">
export async function addProjectDocuments(projectId, files) {
  const form = new FormData();
  for (const file of files ?? []) form.append("files[]", file, file.name);
  const project = await request("POST", `projects/${enc(projectId)}/documents`, { form });
  emitChange("projects");
  return project;
}

export async function deleteProjectDocument(projectId, documentId) {
  const project = await request("DELETE", `projects/${enc(projectId)}/documents/${enc(documentId)}`);
  emitChange("projects");
  return project;
}

// Svarar med { name, type, blob }
export async function getProjectDocument(projectId, documentId) {
  const { blob, type, name } = await request("GET", `projects/${enc(projectId)}/documents/${enc(documentId)}`, { blob: true });
  return { name: name || "dokument", type, blob };
}

/* ---------- Material: artiklar och uttag ---------- */

export async function listArticles({ includeHidden = false } = {}) {
  return request("GET", "articles", { params: { includeHidden: includeHidden ? 1 : 0 } });
}

export async function saveArticle(data) {
  const article = await request(data.id ? "PUT" : "POST", data.id ? `articles/${enc(data.id)}` : "articles", { body: data });
  emitChange("articles");
  return article;
}

// Lägger till startförslagen. Returnerar antal nya.
export async function addArticleTemplate() {
  const { added } = await request("POST", "articles/template", { body: {} });
  emitChange("articles");
  return added;
}

// Filter: from, to, month, date, handled (true/false), projectId, customerId, userId
export async function listMaterials(filter = {}) {
  const { handled, ...rest } = filter;
  return request("GET", "materials", { params: { ...rest, handled: typeof handled === "boolean" ? (handled ? 1 : 0) : undefined } });
}

export async function saveMaterial(data) {
  const material = await request("POST", "materials", { body: data });
  emitChange("materials");
  return material;
}

export async function deleteMaterial(id) {
  await request("DELETE", `materials/${enc(id)}`);
  emitChange("materials");
}

export async function setMaterialsHandled(ids, handled = true) {
  const { count } = await request("POST", "materials/handled", { body: { ids, handled } });
  emitChange("materials");
  return count;
}

// Antal nya (ej hanterade) uttag – räknaren i menyn. Får aldrig stoppa att sidan ritas.
export async function countNewMaterials() {
  try {
    return (await request("GET", "materials/count-new")).count;
  } catch {
    return 0;
  }
}

/* ---------- Gallring ---------- */

export async function countEntriesBefore(cutoff) {
  return request("GET", "retention/count", { params: { cutoff } });
}

export async function purgeEntriesBefore(cutoff) {
  const result = await request("POST", "retention/purge", { body: { cutoff } });
  emitChange("*");
  return result;
}

/* ==========================================================================
   Finns inte i serverläget
   ========================================================================== */

const unavailable = () =>
  Promise.reject(new StoreError("invalid-state", "Den här funktionen finns inte när Tidla ligger på servern. Kopior tas av databasen."));

export const exportBackup = unavailable;
export const importBackup = unavailable;
// Servern har inget "töm allt" – databasen töms av den som driver servern
export const resetAllData = unavailable;
