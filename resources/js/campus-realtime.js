import { createClient } from "@supabase/supabase-js";

export function campusRealtime(makeClient = createClient) {
  // Keep SDK objects outside Alpine reactivity (WebSocket and client internals).
  let client, channel;
  return {
    realtimeStatus: "connecting", tokenTimer: null, signalTimer: null, destroyed: false,
    init() { this.subscribeToChanges(); },
    reportStatus(value) {
      this.realtimeStatus = value;
      window.dispatchEvent(new CustomEvent("campus:connection", { detail: value }));
    },
    onSignal() {
      if (this.destroyed) return;
      clearTimeout(this.signalTimer);
      this.signalTimer = setTimeout(() => {
        window.dispatchEvent(new Event("campus:signal"));
        if (this.$root.dataset.liveList === "1" && !document.hidden && !document.querySelector("dialog[open], input:focus, select:focus, textarea:focus")) {
          location.reload();
        }
      }, 350);
    },
    destroy() {
      this.destroyed = true;
      clearTimeout(this.signalTimer);
      clearTimeout(this.tokenTimer);
      if (channel) void client.removeChannel(channel);
    },
    async subscribeToChanges() {
      const { supabaseUrl, supabasePublishableKey } = this.$root.dataset;
      if (!supabaseUrl || !supabasePublishableKey) {
        this.reportStatus("fallback");
        return;
      }

      try {
        if (new URL(supabaseUrl).protocol !== "https:") {
          this.reportStatus("configuration-error");
          return;
        }
      } catch {
        this.reportStatus("configuration-error");
        return;
      }

      client ??= makeClient(supabaseUrl, supabasePublishableKey, {
        auth: { persistSession: false, autoRefreshToken: false, detectSessionInUrl: false },
      });
      if (!await this.refreshRealtimeToken() || this.destroyed) return;
      channel = client.channel("campusspace-room-monitoring")
        .on("postgres_changes", {
          event: "UPDATE",
          schema: "public",
          table: "campusspace_status_signal",
        }, () => this.onSignal())
        .subscribe((status) => {
          this.reportStatus(status === "SUBSCRIBED" ? "connected" : "fallback");
        });
    },

    async refreshRealtimeToken() {
      try {
        const response = await fetch(this.$root.dataset.sessionUrl, {
          method: "POST", credentials: "same-origin", cache: "no-store", redirect: "error",
          headers: { Accept: "application/json", "X-CSRF-TOKEN": document.querySelector('meta[name="csrf-token"]').content },
        });
        if (!response.ok) throw new Error();
        const { access_token, expires_at } = await response.json();
        if (this.destroyed) return false;
        await client.realtime.setAuth(access_token);
        if (this.destroyed) return false;
        clearTimeout(this.tokenTimer);
        this.tokenTimer = setTimeout(() => this.refreshRealtimeToken(), Math.max(5000, expires_at * 1000 - Date.now() - 45000));
        return true;
      } catch {
        this.reportStatus("fallback");
        if (!this.destroyed) {
          this.tokenTimer = setTimeout(() => channel ? this.refreshRealtimeToken() : this.subscribeToChanges(), 30000);
        }
        return false;
      }
    },

  };
}
