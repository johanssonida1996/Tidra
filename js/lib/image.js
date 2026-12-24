// Förminskar foton innan de laddas upp: snabbare på mobilnätet och mindre plats på servern.
// Bilder som inte går att läsa i webbläsaren (t.ex. HEIC utanför Safari) och allt som inte är en bild skickas orörda.

const MAX_SIDE = 2000;
const QUALITY = 0.85;
const SKIP_BELOW = 400 * 1024; // redan små filer lämnas som de är
const SHRINKABLE = ["image/jpeg", "image/png", "image/webp"];

export async function shrinkImage(file) {
  if (!SHRINKABLE.includes(file.type) || file.size < SKIP_BELOW) return file;
  try {
    // from-image: foton tagna med mobilen ska hamna rätt väg
    const bitmap = await createImageBitmap(file, { imageOrientation: "from-image" });
    const scale = Math.min(1, MAX_SIDE / Math.max(bitmap.width, bitmap.height));
    const canvas = document.createElement("canvas");
    canvas.width = Math.round(bitmap.width * scale);
    canvas.height = Math.round(bitmap.height * scale);
    const context = canvas.getContext("2d");
    context.fillStyle = "#fff"; // genomskinliga PNG-bilder blir vita i stället för svarta
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    bitmap.close?.();
    const blob = await new Promise((resolve) => canvas.toBlob(resolve, "image/jpeg", QUALITY));
    if (!blob || blob.size >= file.size) return file;
    return new File([blob], file.name.replace(/\.[^.]+$/, "") + ".jpg", { type: "image/jpeg", lastModified: Date.now() });
  } catch {
    return file;
  }
}
