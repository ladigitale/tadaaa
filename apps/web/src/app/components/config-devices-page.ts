import "@supersoniks/concorde/input";
import "@supersoniks/concorde/button";
import "@supersoniks/concorde/alert";
import "@supersoniks/concorde/form-layout";
import "@supersoniks/concorde/form-actions";
import "@supersoniks/concorde/toast";
import {SonicToast} from "@supersoniks/concorde/toast";
import {html, LitElement, nothing} from "lit";
import {customElement, state} from "lit/decorators.js";
import {isAccountConnected, loadAccountSettings} from "../account-settings";
import {tf, tx} from "../i18n";
import {
  fetchDeviceAccount,
  testDeviceAccount,
  unlinkDeviceAccount,
  updateDeviceAccount,
  type DeviceAccountView,
} from "../cloud-api/client";
import {read, set} from "../../utils/dataprovider";
import {deviceAccountFormKey, type DeviceAccountForm} from "../dp";
import {formLabelStyles} from "../styles/form-label";
import tailwind from "../../css/tailwind";
import "./account-required-cta";
import "./config-scope-header";
import "./page-shell";
import "./pop-select";

/** Pays proposés (le pays choisit aussi la région de l'API LG : Europe, Amériques, Asie-Pacifique). */
const COUNTRIES = ["FR", "BE", "CH", "LU", "DE", "ES", "IT", "NL", "PT", "GB", "IE", "AT", "CA", "US", "AU"];

/** Page de LG où l'utilisateur crée son jeton d'accès personnel (ThinQ Connect). */
const LG_PAT_URL = "https://connect-pat.lgthinq.com";

/**
 * Réglages « Appareils connectés » : jeton d'accès personnel LG ThinQ (chiffré côté API, jamais réaffiché),
 * pays du compte. Les artefacts qui déclarent `data.devices` pilotent alors les appareils de ce compte, et
 * seulement pour l'utilisateur connecté. Retours (enregistré, essai, erreur) en toast.
 */
@customElement("config-devices-page")
export class ConfigDevicesPage extends LitElement {
  static styles = [tailwind, formLabelStyles];

  @state() private view: DeviceAccountView | null = null;
  @state() private busy = false;
  @state() private loadError = "";

  connectedCallback() {
    super.connectedCallback();
    set(deviceAccountFormKey.path, {token: "", country: "FR"});
    void this.load();
  }

  private async load() {
    if (!isAccountConnected(loadAccountSettings())) return;
    try {
      this.apply(await fetchDeviceAccount());
    } catch (error) {
      this.loadError = error instanceof Error ? error.message : tx("dialogs.unknown_error");
    }
  }

  private apply(view: DeviceAccountView) {
    this.view = view;
    set(deviceAccountFormKey.path, {token: "", country: view.country ?? "FR"});
  }

  private form(): DeviceAccountForm {
    return read(deviceAccountFormKey.path) as DeviceAccountForm;
  }

  private toast(status: "success" | "error" | "info", text: string) {
    SonicToast.add({id: `devices-${Date.now()}`, text: text.replace(/</g, "&lt;"), status});
  }

  private async run(fn: () => Promise<void>) {
    this.busy = true;
    try {
      await fn();
    } catch (error) {
      this.toast("error", error instanceof Error ? error.message : tx("dialogs.unknown_error"));
    } finally {
      this.busy = false;
    }
  }

  private onSave = () =>
    void this.run(async () => {
      const form = this.form();
      const patch: {token?: string; country: string} = {country: form.country};
      if (form.token.trim() !== "") patch.token = form.token.trim();
      this.apply(await updateDeviceAccount(patch));
      this.toast("success", tx("devices.lg.saved"));
    });

  private onUnlink = () =>
    void this.run(async () => {
      this.apply(await unlinkDeviceAccount());
      this.toast("info", tx("devices.lg.unlinked"));
    });

  private onTest = () =>
    void this.run(async () => {
      const result = await testDeviceAccount();
      const names = (result.devices ?? []).map((d) => d.alias || d.model).filter(Boolean);
      this.toast(result.ok ? "success" : "error", names.length ? `${result.message} ${names.join(", ")}` : result.message);
    });

  private renderForm(view: DeviceAccountView) {
    const tokenPlaceholder =
      view.linked && view.tokenHint ? tf("devices.lg.token_saved", {hint: view.tokenHint}) : tx("devices.lg.token_ph");
    const options = COUNTRIES.map((c) => ({value: c, label: c}));
    return html`
      <div formDataProvider=${deviceAccountFormKey.path} class="space-y-5">
        <sonic-alert status=${view.linked ? "success" : "info"} size="sm" data-devices-status>
          ${view.linked
            ? tf("devices.lg.linked", {hint: view.tokenHint ?? "", country: view.country ?? ""})
            : tx("devices.lg.not_linked")}
        </sonic-alert>
        <sonic-button size="sm" variant="outline" href=${LG_PAT_URL} target="_blank" data-create-token
          >${tx("devices.lg.create_token")}</sonic-button
        >
        <sonic-form-layout>
          <sonic-input
            formDataProvider=${deviceAccountFormKey.path}
            name="token"
            type="password"
            autocomplete="off"
            label=${tx("devices.lg.token")}
            placeholder=${tokenPlaceholder}
          ></sonic-input>
          <pop-select
            showLabel
            label=${tx("devices.lg.country")}
            name="country"
            mode="radio"
            variant="outline"
            minWidth="8rem"
            .value=${this.form().country}
            .options=${options}
          ></pop-select>
        </sonic-form-layout>
        <sonic-form-actions>
          <sonic-button type="primary" ?disabled=${this.busy} @click=${this.onSave} data-save
            >${tx("devices.lg.save")}</sonic-button
          >
          <sonic-button variant="outline" ?disabled=${this.busy || !view.linked} @click=${this.onTest} data-test
            >${tx("devices.lg.test")}</sonic-button
          >
          ${view.linked
            ? html`<sonic-button variant="outline" type="danger" ?disabled=${this.busy} @click=${this.onUnlink} data-unlink
                >${tx("devices.lg.unlink")}</sonic-button
              >`
            : nothing}
        </sonic-form-actions>
      </div>
    `;
  }

  render() {
    const connected = isAccountConnected(loadAccountSettings());
    return html`
      <page-shell>
        <div class="space-y-3 border-b-[.18rem] border-current pb-3 sm:space-y-4 sm:pb-4">
          <config-scope-header section="devices"></config-scope-header>
        </div>
        <div class="space-y-6 pt-8">
          ${!connected
            ? html`<account-required-cta messageKey="connectivity.need_account"></account-required-cta>`
            : this.loadError
              ? html`<sonic-alert status="error" size="sm">${this.loadError}</sonic-alert>`
              : !this.view
                ? html`<p class="text-sm text-neutral-500">…</p>`
                : html`<h2 class="text-lg font-semibold m-0">${tx("devices.lg.title")}</h2>
                    ${this.renderForm(this.view)}`}
        </div>
      </page-shell>
    `;
  }
}

declare global {
  interface HTMLElementTagNameMap {
    "config-devices-page": ConfigDevicesPage;
  }
}
