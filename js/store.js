// Tidla – datalager. Vyerna importerar bara den här filen.
//
// js/config.js bestämmer var datan ligger:
//   BACKEND = "local" -> store-local.js (webbläsarens localStorage: testversionen och testerna)
//   BACKEND = "api"   -> store-api.js (PHP/MySQL på servern, mappen api/)
// Båda har samma funktioner, argument, returvärden och StoreError-koder.
//
// Den här filen är genererad av en lista – lägger du till en exporterad funktion i store-local.js
// ska den också in här och i store-api.js.

import { BACKEND } from "./config.js";
import * as local from "./store-local.js";
import * as api from "./store-api.js";

// Samma i båda lägena: konstanter, felklassen, enhetens temaval och minneslagringen som testerna använder
export {
  SCHEMA_VERSION,
  StoreError,
  useStorage,
  getThemePreference,
  setThemePreference,
  DEFAULT_WORK_WEEK,
  HOUR_STEPS,
  TIME_CATEGORIES,
  OVERTIME_MODES,
  VEHICLE_RATES,
  STANDARD_VEHICLES,
  MAX_DOCUMENT_SIZE,
  MATERIAL_LABELS,
  UNITS,
  ARTICLE_TEMPLATE,
} from "./store-local.js";

const impl = BACKEND === "api" ? api : local;

export const {
  onChange,
  init,
  getSettings,
  saveSettings,
  saveTimeType,
  saveVehicleType,
  saveVehicleRates,
  confirmVehicleRates,
  needsSetup,
  setupRequiresCode,
  completeSetup,
  getSession,
  login,
  logout,
  changePassword,
  listUsers,
  getUser,
  saveUser,
  setUserStatus,
  resetPassword,
  deleteUser,
  getScheduledHours,
  getWorkWeek,
  listCustomers,
  saveCustomer,
  setCustomerArchived,
  deleteCustomer,
  listProjects,
  saveProject,
  getProjectHours,
  setProjectStatus,
  setProjectArchived,
  deleteProject,
  addProjectDocuments,
  deleteProjectDocument,
  getProjectDocument,
  listEntries,
  getLastEntryBefore,
  saveEntry,
  saveAbsenceRange,
  deleteEntry,
  approveEntries,
  rejectEntries,
  listMonthLocks,
  lockMonth,
  unlockMonth,
  listArticles,
  saveArticle,
  addArticleTemplate,
  listMaterials,
  saveMaterial,
  deleteMaterial,
  setMaterialsHandled,
  countNewMaterials,
  exportBackup,
  importBackup,
  resetAllData,
  countEntriesBefore,
  purgeEntriesBefore,
} = impl;
