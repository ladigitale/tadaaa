import "@supersoniks/concorde/button";
import "@supersoniks/concorde/badge";
import "@supersoniks/concorde/icon";
import "@supersoniks/concorde/states";
import {html, LitElement, nothing} from "lit";
import {customElement, state} from "lit/decorators.js";
import {handle, subscribe} from "@supersoniks/concorde/decorators";
import {t} from "@supersoniks/concorde/directives/Wording";
import {isAccountConnected} from "../account-settings";
import {
  deleteArtifactMessage,
  fetchArtifactMessages,
  fetchArtifacts,
  fetchArtifactStats,
  setArtifactMessageRead,
  type ArtifactMessageInfo,
  type ArtifactStatsReport,
  type ArtifactSummaryInfo,
} from "../cloud-api/client";
import {artifactInsightsKey, type ArtifactInsightsForm} from "../dp";
import {getAppLocale, tf, tx} from "../i18n";
import {ICON_LIBRARY, ICON_PREFIX} from "../icons";
import {read, set} from "../../utils/dataprovider";
import {confirmDialog, showError} from "../utils/modal-dialog";
import tailwind from "../../css/tailwind";
import "./account-required-cta";
import "./config-scope-header";
import "./page-shell";
import "./pop-select";

const DAYS = 30;
const PAGE = 50;
const DEFAULT_FORM: ArtifactInsightsForm = {
  artifact: "",
  tab: "stats",
  show: "all",
};

/**
 * Statistiques d'usage anonymes et messages des visiteurs d'un artefact (membres qui peuvent le modifier).
 * Choix de l'artefact dans un sonic-pop, onglets = sonic-button radio → `artifactInsights.tab` + sonic-states.
 * Les messages sont des données de visiteurs : rendus comme texte (échappés par Lit), jamais interprétés.
 * Lien direct : `/connectivity/artifacts?artifact=<id ou slug>`.
 */
@customElement("config-artifact-insights-page")
export class ConfigArtifactInsightsPage extends LitElement {
  static styles = [tailwind];

  @state() private connected = false;
  @state() private loadingList = false;
  @state() private loading = false;
  @state() private artifacts: ArtifactSummaryInfo[] = [];
  @state() private stats: ArtifactStatsReport | null = null;
  @state() private messages: ArtifactMessageInfo[] = [];
  @state() private unread = 0;
  @state() private total = 0;
  @state() private hasMore = false;

  /**
   * Abonnements aux feuilles : le sélecteur et les boutons radio écrivent `artifact` / `show` dans l'objet
   * du formulaire, ce qui ne notifie pas un abonné à l'objet entier (il garderait l'ancienne valeur).
   */
  @subscribe(artifactInsightsKey.artifact)
  @state()
  artifact = "";

  @subscribe(artifactInsightsKey.show)
  @state()
  show: ArtifactInsightsForm["show"] = "all";

  /** Dernière requête lancée : une réponse plus ancienne (changement rapide d'artefact) est ignorée. */
  private requestSeq = 0;

  connectedCallback() {
    super.connectedCallback();
    const existing = read(artifactInsightsKey.path) as
      ArtifactInsightsForm | undefined;
    const fromUrl = new URLSearchParams(location.search).get("artifact") ?? "";
    set(artifactInsightsKey.path, {
      ...DEFAULT_FORM,
      ...existing,
      ...(fromUrl ? {artifact: fromUrl} : {}),
    });
    void this.loadArtifacts();
  }

  @handle(artifactInsightsKey.artifact)
  onArtifactChange(artifact: string) {
    this.artifact = artifact ?? "";
    void this.reload();
  }

  @handle(artifactInsightsKey.show)
  onShowChange(show: ArtifactInsightsForm["show"]) {
    this.show = show === "unread" ? "unread" : "all";
    void this.reloadMessages().catch((error) => showError(error));
  }

  private get artifactId(): string {
    return this.artifact ?? "";
  }

  private async loadArtifacts() {
    this.connected = isAccountConnected();
    if (!this.connected) return;
    this.loadingList = true;
    try {
      this.artifacts = await fetchArtifacts();
      const current = this.artifactId;
      const known = this.artifacts.some(
        (a) => a.id === current || a.slug === current
      );
      if (!known && this.artifacts.length > 0) {
        set(artifactInsightsKey.artifact, this.artifacts[0].id);
      } else if (current) {
        await this.reload();
      }
    } catch (error) {
      await showError(error);
    } finally {
      this.loadingList = false;
    }
  }

  private async reload() {
    const id = this.artifactId;
    if (!id || !this.connected) return;
    const seq = ++this.requestSeq;
    this.loading = true;
    try {
      const [stats] = await Promise.all([
        fetchArtifactStats(id, DAYS),
        this.reloadMessages(),
      ]);
      if (seq !== this.requestSeq) return;
      this.stats = stats;
    } catch (error) {
      if (seq !== this.requestSeq) return;
      this.stats = null;
      await showError(error);
    } finally {
      if (seq === this.requestSeq) this.loading = false;
    }
  }

  private async reloadMessages(append = false) {
    const id = this.artifactId;
    if (!id || !this.connected) return;
    const offset = append ? this.messages.length : 0;
    const unreadOnly = this.show === "unread";
    const page = await fetchArtifactMessages(id, {
      unread: unreadOnly,
      limit: PAGE,
      offset,
    });
    // Artefact ou filtre changé pendant la requête : la réponse ne correspond plus à l'écran.
    if (id !== this.artifactId || unreadOnly !== (this.show === "unread")) return;
    this.messages = append ? [...this.messages, ...page.member] : page.member;
    this.unread = page.unread;
    this.total = page.total;
    this.hasMore =
      offset + page.member.length <
      (unreadOnly ? page.unread : page.total);
  }

  private onMore = async () => {
    try {
      await this.reloadMessages(true);
    } catch (error) {
      await showError(error);
    }
  };

  private async onToggleRead(message: ArtifactMessageInfo) {
    try {
      const updated = await setArtifactMessageRead(
        this.artifactId,
        message.id,
        !message.read
      );
      this.messages = this.messages.map((m) =>
        m.id === updated.id ? updated : m
      );
      this.unread += updated.read ? -1 : 1;
    } catch (error) {
      await showError(error);
    }
  }

  private async onDelete(message: ArtifactMessageInfo) {
    const ok = await confirmDialog({
      title: tx("artifact_insights.delete_title"),
      message: tf("artifact_insights.delete_confirm", {
        date: this.formatDate(message.createdAt),
      }),
      danger: true,
    });
    if (!ok) return;
    try {
      await deleteArtifactMessage(this.artifactId, message.id);
      this.messages = this.messages.filter((m) => m.id !== message.id);
      this.total -= 1;
      if (!message.read) this.unread -= 1;
    } catch (error) {
      await showError(error);
    }
  }

  private formatDate(value: string): string {
    try {
      return new Date(value).toLocaleString(getAppLocale(), {
        dateStyle: "short",
        timeStyle: "short",
      });
    } catch {
      return value;
    }
  }

  private formatDay(day: string): string {
    try {
      return new Date(`${day}T00:00:00Z`).toLocaleDateString(getAppLocale(), {
        day: "numeric",
        month: "short",
        timeZone: "UTC",
      });
    } catch {
      return day;
    }
  }

  render() {
    return html`
      <page-shell>
        <config-scope-header section="artifactInsights"></config-scope-header>
        ${
          !this.connected
            ? html`<account-required-cta
                messageKey="artifact_insights.need_account"
              ></account-required-cta>`
            : this.renderConnected()
        }
      </page-shell>
    `;
  }

  private renderConnected() {
    if (this.loadingList) return html`<p>…</p>`;
    if (this.artifacts.length === 0) {
      return html`<p>${t("artifact_insights.no_artifacts")}</p>`;
    }
    const options = this.artifacts.map((a) => ({
      value: a.id,
      label: a.title || a.slug,
      keywords: a.slug,
    }));
    const selected =
      this.artifacts.find(
        (a) => a.id === this.artifactId || a.slug === this.artifactId
      )?.id ?? "";
    const tabs = {
      "^stats$": () => this.renderStats(),
      "^messages$": () => this.renderMessages(),
      fallback: () => this.renderStats(),
    };

    return html`
      <div
        class="mb-5 flex flex-wrap items-center gap-3"
        formDataProvider=${artifactInsightsKey.path}
      >
        <pop-select
          label=${tx("artifact_insights.artifact")}
          name="artifact"
          mode="radio"
          size="sm"
          variant="outline"
          minWidth="16rem"
          searchPlaceholder=${tx("artifact_insights.search_ph")}
          emptyLabel=${tx("artifact_insights.search_empty")}
          .value=${selected}
          .options=${options}
        ></pop-select>
        <div class="flex flex-wrap gap-1.5" role="tablist">
          <sonic-button
            radio
            name="tab"
            value="stats"
            size="sm"
            variant="outline"
          >
            ${t("artifact_insights.tab_stats")}
          </sonic-button>
          <sonic-button
            radio
            name="tab"
            value="messages"
            size="sm"
            variant="outline"
          >
            ${t("artifact_insights.tab_messages")}
            ${
              this.unread > 0
                ? html`<sonic-badge size="xs" type="primary" slot="suffix"
                    >${this.unread}</sonic-badge
                  >`
                : nothing
            }
          </sonic-button>
        </div>
      </div>
      ${
        this.loading
          ? html`<p>…</p>`
          : html`<sonic-states
              dataProvider=${artifactInsightsKey.path}
              data-path="tab"
              .states=${tabs}
            ></sonic-states>`
      }
    `;
  }

  private renderStats() {
    const stats = this.stats;
    if (!stats) return nothing;
    const maxDay = Math.max(1, ...stats.days.map((d) => d.open));
    const refs = Object.entries(stats.ref).slice(0, 8);
    const devices = Object.entries(stats.device);
    const deviceTotal = devices.reduce((sum, [, n]) => sum + n, 0);

    return html`
      <section class="mb-6">
        <div class="flex items-baseline justify-between gap-2 mb-2">
          <h3 class="font-medium">${t("artifact_insights.opens")}</h3>
          <span class="text-2xl font-semibold tabular-nums"
            >${stats.totals.open}</span
          >
        </div>
        <div
          class="flex items-end gap-[2px] h-28 border-b border-[color:var(--sc-border)]"
          role="img"
          aria-label=${tf("artifact_insights.opens_aria", {
            n: String(stats.totals.open),
            days: String(stats.days.length),
          })}
        >
          ${stats.days.map(
            (d) => html`
              <div
                class="flex-1 min-w-0 rounded-t-sm bg-[color:var(--sc-primary)]"
                style="height: ${d.open === 0 ? 0 : Math.max(4, (d.open / maxDay) * 100)}%"
                title="${this.formatDay(d.day)} · ${d.open}"
              ></div>
            `
          )}
        </div>
        <div class="flex justify-between text-xs mt-1 tabular-nums">
          <span>${this.formatDay(stats.from)}</span>
          <span>${this.formatDay(stats.to)}</span>
        </div>
      </section>

      <section class="grid gap-4 sm:grid-cols-3 mb-6">
        <div
          class="rounded-[var(--sc-rounded)] border border-[color:var(--sc-border)] p-3"
        >
          <h3 class="font-medium mb-2">${t("artifact_insights.device")}</h3>
          ${devices.map(
            ([name, n]) => html`
              <div class="flex justify-between gap-2 tabular-nums">
                <span>${tx(`artifact_insights.device_${name}`)}</span>
                <span
                  >${n}${
                    deviceTotal > 0
                      ? html` · ${Math.round((n / deviceTotal) * 100)} %`
                      : nothing
                  }</span
                >
              </div>
            `
          )}
        </div>
        <div
          class="rounded-[var(--sc-rounded)] border border-[color:var(--sc-border)] p-3"
        >
          <h3 class="font-medium mb-2">${t("artifact_insights.ref")}</h3>
          ${
            refs.length === 0
              ? html`<span>—</span>`
              : refs.map(
                  ([host, n]) => html`
                    <div class="flex justify-between gap-2 tabular-nums">
                      <span class="truncate"
                        >${
                        host === "direct"
                          ? tx("artifact_insights.ref_direct")
                          : host
                      }</span
                      >
                      <span>${n}</span>
                    </div>
                  `
                )
          }
        </div>
        <div
          class="rounded-[var(--sc-rounded)] border border-[color:var(--sc-border)] p-3"
        >
          <h3 class="font-medium mb-2">${t("artifact_insights.time")}</h3>
          <div class="text-2xl font-semibold">${stats.time.median ?? "—"}</div>
          <div class="text-sm">
            ${tf("artifact_insights.time_median", {
              n: String(stats.totals.time),
            })}
          </div>
        </div>
      </section>

      ${
        Object.keys(stats.track).length > 0
          ? html`
              <section class="mb-6">
                <h3 class="font-medium mb-2">
                  ${t("artifact_insights.track")}
                </h3>
                ${Object.entries(stats.track).map(([name, values]) =>
                this.renderTrack(name, values)
              )}
              </section>
            `
          : nothing
      }
    `;
  }

  private renderTrack(name: string, values: Record<string, number>) {
    const entries = Object.entries(values).sort((a, b) => b[1] - a[1]);
    const max = Math.max(1, ...entries.map(([, n]) => n));
    return html`
      <div class="mb-4">
        <div class="text-sm font-medium mb-1">${name}</div>
        ${entries.map(
          ([value, n]) => html`
            <div class="flex items-center gap-2 text-sm tabular-nums">
              <span class="w-28 shrink-0 truncate" title=${value}
                >${value === "" ? "—" : value}</span
              >
              <div class="flex-1 h-3">
                <div
                  class="h-full rounded-sm bg-[color:var(--sc-primary)]"
                  style="width: ${Math.max(2, (n / max) * 100)}%"
                ></div>
              </div>
              <span class="w-10 text-right">${n}</span>
            </div>
          `
        )}
      </div>
    `;
  }

  private renderMessages() {
    return html`
      <div
        class="flex flex-wrap items-center justify-between gap-2 mb-3"
        formDataProvider=${artifactInsightsKey.path}
      >
        <div class="flex gap-1.5">
          <sonic-button
            radio
            name="show"
            value="all"
            size="sm"
            variant="outline"
          >
            ${tf("artifact_insights.show_all", {n: String(this.total)})}
          </sonic-button>
          <sonic-button
            radio
            name="show"
            value="unread"
            size="sm"
            variant="outline"
          >
            ${tf("artifact_insights.show_unread", {n: String(this.unread)})}
          </sonic-button>
        </div>
      </div>
      ${
        this.messages.length === 0
          ? html`<p>${t("artifact_insights.no_messages")}</p>`
          : this.messages.map((m) => this.renderMessage(m))
      }
      ${
        this.hasMore
          ? html`<div class="mt-3">
              <sonic-button size="sm" @click=${this.onMore}
                >${t("artifact_insights.more")}</sonic-button
              >
            </div>`
          : nothing
      }
    `;
  }

  private renderMessage(message: ArtifactMessageInfo) {
    return html`
      <article class="border-t border-[color:var(--sc-border)] py-3">
        <div
          class="flex flex-wrap items-center justify-between gap-2 mb-1 text-sm"
        >
          <div class="flex flex-wrap items-center gap-2">
            ${
              message.read
                ? nothing
                : html`<sonic-badge size="xs" type="primary"
                    >${t("artifact_insights.new")}</sonic-badge
                  >`
            }
            <time datetime=${message.createdAt}
              >${this.formatDate(message.createdAt)}</time
            >
            ${
              message.contact
                ? html`<span class="font-medium break-all"
                    >${message.contact}</span
                  >`
                : nothing
            }
          </div>
          <div class="flex gap-2">
            <sonic-button size="xs" @click=${() => this.onToggleRead(message)}>
              <sonic-icon
                slot="prefix"
                library=${ICON_LIBRARY}
                prefix=${ICON_PREFIX}
                name=${message.read ? "mail" : "mail-open"}
                size="sm"
              ></sonic-icon>
              ${
                message.read
                  ? t("artifact_insights.mark_unread")
                  : t("artifact_insights.mark_read")
              }
            </sonic-button>
            <sonic-button
              size="xs"
              type="danger"
              @click=${() => this.onDelete(message)}
            >
              ${t("artifact_insights.delete")}
            </sonic-button>
          </div>
        </div>
        <p class="whitespace-pre-wrap break-words">${message.text}</p>
      </article>
    `;
  }
}

declare global {
  interface HTMLElementTagNameMap {
    "config-artifact-insights-page": ConfigArtifactInsightsPage;
  }
}
