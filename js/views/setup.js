// Skapa konto (första start). Ser ut som inloggningen: ett formulär med företagsnamn och
// administratörens konto. Organisationsnummer och arbetstid fylls i efter inloggningen –
// arbetstiden får förvalet mån–fre 8 h tills dess.
// Visas bara när det inte finns några användare (i testversionen alltid). Därefter loggas admin in och hamnar på "Kom igång".
import * as store from "../store.js";
import { html, setHTML } from "../lib/html.js";
import { MIN_PASSWORD_LENGTH } from "../auth.js";
import {
  field, input, passwordToggle, bindPasswordToggles, showFormErrors, clearFormErrors, setBusy, notify, confirmDialog,
} from "../lib/ui.js";
import { authLayout, authSwitch } from "./auth-layout.js";
import { DEMO_MODE } from "../config.js";

const HERO = {
  headline: "Kom igång med Tidla.",
  lead: "Skapa ett konto för ditt byggföretag. Resten ställer du in när du är inloggad.",
  features: ["Klart på en minut", "Ingen installation", "Funkar i mobilen"],
};

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

export function render(container, ctx) {
  setHTML(
    container,
    authLayout(
      html`
        ${authSwitch("signup")}
        <div class="auth__intro">
          <h1 class="auth__title">Skapa konto</h1>
          <p class="auth__subtitle">Du blir administratör och kan lägga till kunder, projekt och medarbetare.</p>
        </div>

        <form class="form auth__form" data-setup-form novalidate>
          <div class="form-error" data-form-error role="alert" tabindex="-1" hidden></div>

          ${field({
            id: "setup-company",
            label: "Företagsnamn",
            help: "Visas under logotypen i menyn.",
            control: input({ id: "setup-company", name: "companyName", iconName: "building", autocomplete: "organization", required: true, help: true }),
          })}
          ${field({
            id: "setup-name",
            label: "Ditt namn",
            control: input({ id: "setup-name", name: "name", iconName: "user", autocomplete: "name", required: true }),
          })}
          ${field({
            id: "setup-email",
            label: "E-post",
            help: "Det är den du loggar in med.",
            control: input({
              id: "setup-email", name: "email", type: "email", iconName: "mail",
              autocomplete: "username", inputmode: "email", autocapitalize: "none", spellcheck: "false", required: true, help: true,
            }),
          })}
          ${field({
            id: "setup-password",
            label: "Lösenord",
            help: `Minst ${MIN_PASSWORD_LENGTH} tecken.`,
            control: input({
              id: "setup-password", name: "password", type: "password", iconName: "lock",
              action: passwordToggle("setup-password"), autocomplete: "new-password", required: true, help: true,
            }),
          })}

          <div data-setup-code-field hidden>
            ${field({
              id: "setup-code",
              label: "Installationskod",
              help: "Koden du fick av den som lade upp Tidla.",
              control: input({ id: "setup-code", name: "setupCode", iconName: "lock", autocomplete: "off", autocapitalize: "none", spellcheck: "false", help: true }),
            })}
          </div>

          <button type="submit" class="btn btn--primary btn--lg btn--block">Skapa konto</button>
        </form>

        <p class="auth__footnote">Är du medarbetare? Be din administratör om en inbjudan.</p>
      `,
      HERO,
    ),
  );

  bindPasswordToggles(container);

  const form = container.querySelector("[data-setup-form]");
  // Servern kan kräva en installationskod så att ingen utomstående hinner skapa första kontot
  let needsCode = false;
  store.setupRequiresCode().then((required) => {
    needsCode = required;
    container.querySelector("[data-setup-code-field]").hidden = !required;
  });
  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    clearFormErrors(form);
    const value = (name) => form.elements[name].value;

    // Snabbkontroll i webbläsaren – store.completeSetup() kontrollerar allt igen
    const fields = {};
    if (!value("companyName").trim()) fields.companyName = "Ange företagets namn.";
    if (!value("name").trim()) fields.name = "Ange ditt namn.";
    if (!EMAIL_RE.test(value("email").trim())) fields.email = "Ange en giltig e-postadress.";
    if (value("password").length < MIN_PASSWORD_LENGTH) fields.password = `Lösenordet måste ha minst ${MIN_PASSWORD_LENGTH} tecken.`;
    if (needsCode && !value("setupCode").trim()) fields.setupCode = "Ange installationskoden.";
    if (Object.keys(fields).length) {
      showFormErrors(form, { message: "Kontrollera de markerade fälten.", fields });
      return;
    }

    // Testversionen: ett företag per webbläsare – ett nytt konto ersätter det som finns.
    // (I den riktiga versionen skapas nya företag på servern i fas 2.)
    if (DEMO_MODE && !(await store.needsSetup())) {
      const ok = await confirmDialog({
        title: "Skapa ett nytt företag?",
        message: "Det som finns i Tidla i den här webbläsaren raderas. Sedan skapas ditt företag och du blir administratör.",
        confirmLabel: "Radera och skapa konto",
        danger: true,
      });
      if (!ok) return;
      await store.resetAllData();
    }

    const button = form.querySelector('button[type="submit"]');
    setBusy(button, true);
    try {
      await store.completeSetup({
        companyName: value("companyName"),
        admin: { name: value("name"), email: value("email"), password: value("password") },
        setupCode: needsCode ? value("setupCode").trim() : undefined,
      });
      notify("Välkommen! Nu gör vi Tidla redo för dina medarbetare.");
      ctx.navigate("kom-igang");
    } catch (error) {
      setBusy(button, false);
      showFormErrors(form, error);
    }
  });
}
