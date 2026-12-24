// Markering på tidrader som admin har lagt in eller ändrat åt någon annan – eftersom tiden ligger till grund för lön
// ska den anställde kunna se vad som hände och vad som gällde tidigare.
import { toISODate, formatShort } from "./dates.js";
import { formatHoursUnit } from "./format.js";

// "Ändrad av Test Admin 24 dec, tidigare 8,5 h" · "Inlagd av Test Admin 24 dec"
export function changeNote(entry) {
  if (!entry?.changedByName) return "";
  const when = entry.changedAt ? ` ${formatShort(toISODate(new Date(entry.changedAt)))}` : "";
  if (entry.prevHours === null || entry.prevHours === undefined) return `Inlagd av ${entry.changedByName}${when}`;
  const was = [formatHoursUnit(entry.prevHours), entry.prevDate ? `på ${formatShort(entry.prevDate)}` : ""].filter(Boolean).join(" ");
  return `Ändrad av ${entry.changedByName}${when}, tidigare ${was}`;
}
