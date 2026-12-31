(function () {
  const previous = window.onload;
  window.onload = function () {
    Vue.prototype.lang = window.lang;
    new Vue({
      components: { comConfig },
      data() {
        return {
          data: null,
          form: { enabled: 1, interval: 6, mode: "check", hour: 3 },
          busy: "",
          editing: false,
          confirmed: false,
          page: 1,
          modes: { check: "仅检测", patch: "自动安装补丁", system: "自动安装补丁和系统更新" },
          upgradeUrl: "/" + location.pathname.split("/")[1] + "/configuration_upgrade.htm",
        };
      },
      computed: {
        report() { return this.data.report; },
        entries() { return this.data.history.slice((this.page - 1) * 10, this.page * 10); },
        installing() { return this.form.enabled === 1 && this.form.mode !== "check"; },
        stable() { return this.data.local.channel === "stable" && this.data.local.patch_channel === "stable"; },
        nextCheck() {
          if (!this.data.next) return "已暂停";
          return this.data.next * 1000 <= Date.now() + 1000 ? "等待定时任务" : this.format(this.data.next);
        },
      },
      methods: {
        format(time) {
          const options = {
            timeZone: this.data.timezone, hour12: false, year: "numeric", month: "2-digit",
            day: "2-digit", hour: "2-digit", minute: "2-digit", second: "2-digit",
          };
          return new Date(time * 1000).toLocaleString("zh-CN", options);
        },
        channel(value) { return ({ stable: "正式版", beta: "内测版" })[value] || "未知通道"; },
        hourLabel(h) { return String(h).padStart(2, "0") + ":00 - " + String(h).padStart(2, "0") + ":59"; },
        edit() {
          this.form = Object.assign({}, this.data.settings);
          this.confirmed = false;
          this.editing = true;
        },
        async request(action, send) {
          if (this.busy) return;
          this.busy = action;
          try {
            const res = await send();
            if (res.data.status !== 200) throw res;
            this.data = res.data.data;
            this.page = 1;
            this.editing = false;
            if (action === "save") this.$message.success("更新策略已保存");
            if (action === "check" && this.report && !this.report.system_error && !this.report.patch_error) {
              sessionStorage.removeItem("patchReminderData");
              this.$message.success("检测完成");
            }
          } catch (error) {
            this.$message.error((error.data && error.data.msg) || "请求失败，请稍后重试");
          } finally {
            this.busy = "";
          }
        },
        load() { return this.request("load", () => Axios.get("/auto_update/status")); },
        check() { return this.request("check", () => Axios.post("/auto_update/check")); },
        save() {
          const payload = Object.assign({}, this.form, { confirm: this.confirmed });
          return this.request("save", () => Axios.put("/auto_update/settings", payload));
        },
      },
      created() {
        document.title = "自动更新 - " + (localStorage.getItem("back_website_name") || "管理后台");
        this.load();
      },
    }).$mount(".auto-update");
    if (typeof previous === "function") previous();
  };
})();
