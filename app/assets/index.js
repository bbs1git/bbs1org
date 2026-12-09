const toastEl = () => document.getElementById("toast");
const showToast = (message) => {
    const toast = toastEl();
    if (!toast) return;
    toast.textContent = message;
    toast.hidden = false;
    clearTimeout(window.__toastTimer);
    window.__toastTimer = setTimeout(() => toast.hidden = true, 1800);
};
const formActionUrl = (form) => {
    if (!form) return window.location.href;
    const attr = typeof form.getAttribute === "function" ? form.getAttribute("action") : null;
    if (typeof attr === "string" && attr !== "") return attr;
    try {
        const prop = form.action;
        if (typeof prop === "string" && prop !== "") return prop;
    } catch (_) {}
    return window.location.href;
};
window.formActionUrl = formActionUrl;
const takeOverResponsePage = (response, text) => {
    window.bbs1AttachmentUpload?.afterSubmit();
    if (response.redirected && response.url && response.url !== window.location.href) {
        window.location.replace(response.url);
        return;
    }
    document.open();
    document.write(text);
    document.close();
};
const pluginLocalFilter = {enabledOnly: false};
const applyPluginLocalFilter = () => {
    const panel = document.querySelector(".plugin-local-list-panel");
    const list = panel?.querySelector("[data-plugin-local-list]");
    if (!list) return;
    const input = panel.querySelector("[data-plugin-local-search]");
    const query = input ? input.value.trim().toLocaleLowerCase() : "";
    let matches = 0;
    list.querySelectorAll("[data-plugin-local-search-text]").forEach(item => {
        const text = (item.dataset.pluginLocalSearchText || "").toLocaleLowerCase();
        const matched = (query === "" || text.includes(query)) && (!pluginLocalFilter.enabledOnly || item.classList.contains("plugin-local-enabled"));
        item.hidden = !matched;
        item.classList.toggle("is-hidden", !matched);
        if (matched) matches++;
    });
    const empty = list.querySelector("[data-plugin-local-empty]");
    if (empty) {
        empty.hidden = matches > 0;
        empty.classList.toggle("is-hidden", matches > 0);
    }
};
const syncPluginLocalFilterLink = () => {
    document.querySelectorAll("[data-plugin-local-filter]").forEach(link => {
        link.classList.toggle("is-active", pluginLocalFilter.enabledOnly);
        link.setAttribute("aria-pressed", pluginLocalFilter.enabledOnly ? "true" : "false");
    });
};
const filterLocalPlugins = e => {
    const input = e.target instanceof HTMLInputElement && e.target.matches("[data-plugin-local-search]") ? e.target : null;
    if (!input) return;
    applyPluginLocalFilter();
};
document.addEventListener("input", filterLocalPlugins);
document.addEventListener("search", filterLocalPlugins);
document.addEventListener("click", e => {
    const link = e.target.closest("[data-plugin-local-filter]");
    if (!link) return;
    e.preventDefault();
    pluginLocalFilter.enabledOnly = !pluginLocalFilter.enabledOnly;
    syncPluginLocalFilterLink();
    applyPluginLocalFilter();
});
if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", syncPluginLocalFilterLink);
else syncPluginLocalFilterLink();
const pluginDescOf = button => {
    const row = button.closest(".plugin-desc-row");
    return row ? row.querySelector(".plugin-desc") : null;
};
const syncPluginDescToggles = () => {
    document.querySelectorAll("[data-plugin-desc-toggle]").forEach(button => {
        const desc = pluginDescOf(button);
        if (!desc) return;
        const open = (button.closest(".plugin-item")?.classList.contains("is-desc-open")) || false;
        button.hidden = !open && desc.scrollHeight <= desc.clientHeight + 1;
    });
};
const togglePluginDesc = button => {
    const row = button.closest(".plugin-item");
    if (!row) return;
    const open = !row.classList.contains("is-desc-open");
    row.classList.toggle("is-desc-open", open);
    button.setAttribute("aria-expanded", open ? "true" : "false");
    button.textContent = open ? "收起" : "展开";
    syncPluginDescToggles();
};
let pluginDescSyncTimer = 0;
const schedulePluginDescSync = () => {
    clearTimeout(pluginDescSyncTimer);
    pluginDescSyncTimer = setTimeout(syncPluginDescToggles, 60);
};
document.addEventListener("click", e => {
    const button = e.target.closest("[data-plugin-desc-toggle]");
    if (button) togglePluginDesc(button);
});
window.addEventListener("load", syncPluginDescToggles);
window.addEventListener("resize", schedulePluginDescSync);
if (window.MutationObserver && document.body) new MutationObserver(schedulePluginDescSync).observe(document.body, {childList: true, subtree: true});
const markButtonPending = button => {
    if (!button) return;
    button.classList.add("is-click-pending");
    button.setAttribute("aria-busy", "true");
};
window.addEventListener("pageshow", () => {
    document.querySelectorAll(".is-click-pending").forEach(button => {
        button.classList.remove("is-click-pending");
        button.removeAttribute("aria-busy");
    });
});
const modal = document.getElementById("notify-modal");
const modalBody = document.getElementById("notify-modal-body");
const modalTitle = document.getElementById("notify-modal-title");
let confirmResolve = null;
const closeModal = () => {
    if (confirmResolve) {
        const resolve = confirmResolve;
        confirmResolve = null;
        resolve(false);
    }
    if (modal) modal.hidden = true;
    if (modalBody) modalBody.innerHTML = "";
};
const openModal = (title, html) => {
    if (!modal || !modalBody) return;
    if (modalTitle) modalTitle.textContent = title;
    modalBody.innerHTML = html;
    modal.hidden = false;
    modalBody.querySelector("[autofocus]")?.focus();
};
const mobileMenu = document.getElementById("mobile-menu");
const mobileMenuOpen = document.querySelector("[data-mobile-menu-open]");
const closeMobileMenu = () => {
    if (!mobileMenu) return;
    mobileMenu.hidden = true;
    document.body.classList.remove("mobile-menu-open");
    if (mobileMenuOpen) mobileMenuOpen.setAttribute("aria-expanded", "false");
};
const openMobileMenu = async () => {
    if (!mobileMenu) return;
    mobileMenu.hidden = false;
    document.body.classList.add("mobile-menu-open");
    if (mobileMenuOpen) mobileMenuOpen.setAttribute("aria-expanded", "true");
    const body = mobileMenu.querySelector(".mobile-menu-body");
    if (!body || body.dataset.loaded) return;
    body.dataset.loaded = "loading";
    body.textContent = "加载中…";
    try {
        const response = await fetch(mobileMenu.dataset.mobileMenuUrl, {headers: {"X-Requested-With": "XMLHttpRequest"}});
        if (!response.ok) throw new Error();
        body.innerHTML = await response.text();
        body.dataset.loaded = "1";
    } catch {
        delete body.dataset.loaded;
        body.textContent = "加载失败，请重新打开菜单";
    }
};
if (mobileMenuOpen) mobileMenuOpen.addEventListener("click", openMobileMenu);
document.addEventListener("click", e => {
    const button = e.target instanceof Element ? e.target.closest("[data-profile-toggle]") : null;
    if (!button) return;
    const disclosure = button.closest("[data-profile-disclosure]");
    const detail = disclosure?.querySelector("[data-profile-edit]");
    if (!detail) return;
    const open = detail.classList.contains("is-hidden");
    detail.classList.toggle("is-hidden", !open);
    button.setAttribute("aria-expanded", open ? "true" : "false");
    if (open) detail.querySelector("input, select, textarea")?.focus();
});
const forumMoreToggle = document.querySelector("[data-forum-more-toggle]");
const forumMoreRegion = document.getElementById("forum-more-region");
if (forumMoreToggle && forumMoreRegion) {
    forumMoreToggle.addEventListener("click", () => {
        const open = forumMoreRegion.hidden;
        forumMoreRegion.hidden = !open;
        forumMoreToggle.setAttribute("aria-expanded", open ? "true" : "false");
    });
}
document.addEventListener("click", e => {
    const target = e.target instanceof Element ? e.target : null;
    if (target && target.closest("[data-mobile-menu-close]")) {
        closeMobileMenu();
        return;
    }
    if (mobileMenu && !mobileMenu.hidden && target === mobileMenu) closeMobileMenu();
});
document.addEventListener("keydown", e => {
    if (e.key === "Escape") closeMobileMenu();
});
const finishConfirm = (ok) => {
    const resolve = confirmResolve;
    confirmResolve = null;
    if (modal) modal.hidden = true;
    if (modalBody) modalBody.innerHTML = "";
    if (resolve) resolve(ok);
};
const _openModalBox = (title, fallback, builderFn) => new Promise(resolve => {
    if (!modal || !modalBody) { resolve(fallback); return; }
    if (confirmResolve) {
        const previous = confirmResolve;
        confirmResolve = null;
        previous(false);
    }
    confirmResolve = resolve;
    if (modalTitle) modalTitle.textContent = title;
    modalBody.innerHTML = "";
    const box = document.createElement("div");
    const cancel = document.createElement("button");
    cancel.type = "button";
    cancel.className = "btn alt";
    cancel.textContent = "取消";
    const ok = document.createElement("button");
    ok.type = "button";
    ok.className = "danger";
    const focusEl = builderFn(box, cancel, ok);
    modalBody.appendChild(box);
    modal.hidden = false;
    focusEl.focus();
    if (focusEl === ok || focusEl === cancel) return;
    if (focusEl.select) focusEl.select();
});
const openConfirm = (message, title = "确认操作") => _openModalBox(title, false, (box, cancel, ok) => {
    box.className = "confirm-box";
    const text = document.createElement("p");
    text.className = "confirm-message";
    text.textContent = message;
    const actions = document.createElement("div");
    actions.className = "confirm-actions";
    cancel.addEventListener("click", () => finishConfirm(false));
    ok.textContent = "确定";
    ok.addEventListener("click", () => finishConfirm(true));
    actions.append(cancel, ok);
    box.append(text, actions);
    return cancel;
});
document.addEventListener("click", e => {
    const button = e.target.closest("[data-plugin-upload-open]");
    if (!button) return;
    const template = document.querySelector("[data-plugin-upload-template]");
    if (!template) return;
    openModal("插件上传", template.innerHTML);
    modalBody?.querySelector("[data-plugin-upload-file]")?.focus();
});
const openPluginUninstallConfirm = (message, title = "卸载插件") => _openModalBox(title, false, (box, cancel, ok) => {
    box.className = "confirm-box";
    const text = document.createElement("p");
    text.className = "confirm-message";
    text.textContent = message;
    const option = document.createElement("label");
    option.className = "confirm-check";
    const checkbox = document.createElement("input");
    checkbox.type = "checkbox";
    checkbox.checked = true;
    const labelText = document.createElement("span");
    labelText.textContent = "保留插件数据";
    option.append(checkbox, labelText);
    const actions = document.createElement("div");
    actions.className = "confirm-actions";
    cancel.addEventListener("click", () => finishConfirm(false));
    ok.textContent = "卸载";
    ok.addEventListener("click", () => finishConfirm({keepData: checkbox.checked}));
    actions.append(cancel, ok);
    box.append(text, option, actions);
    return checkbox;
});
const openPluginMarketInstallConfirm = (message, action = "安装") => _openModalBox(action + "插件", false, (box, cancel, ok) => {
    box.className = "confirm-box";
    const text = document.createElement("p");
    text.className = "confirm-message";
    text.textContent = message;
    const option = document.createElement("label");
    option.className = "confirm-check";
    const checkbox = document.createElement("input");
    checkbox.type = "checkbox";
    checkbox.checked = true;
    const labelText = document.createElement("span");
    labelText.textContent = "自动启用插件";
    option.append(checkbox, labelText);
    const actions = document.createElement("div");
    actions.className = "confirm-actions";
    cancel.addEventListener("click", () => finishConfirm(false));
    ok.textContent = action;
    ok.addEventListener("click", () => finishConfirm({autoEnable: checkbox.checked}));
    actions.append(cancel, ok);
    box.append(text, option, actions);
    return checkbox;
});
const openPrompt = (message, title = "请输入", value = "1") => _openModalBox(title, null, (box, cancel, ok) => {
    box.className = "confirm-box prompt-box";
    const text = document.createElement("p");
    text.className = "confirm-message";
    text.textContent = message;
    const input = document.createElement("input");
    input.className = "prompt-input";
    input.type = "number";
    input.min = "1";
    input.step = "1";
    input.value = String(value || "1");
    const actions = document.createElement("div");
    actions.className = "confirm-actions";
    const done = () => { finishConfirm(String(Math.max(1, parseInt(input.value || "1", 10) || 1))); };
    cancel.addEventListener("click", () => finishConfirm(null));
    ok.textContent = "确定";
    ok.addEventListener("click", done);
    input.addEventListener("keydown", e => { if (e.key === "Enter") { e.preventDefault(); done(); } });
    actions.append(cancel, ok);
    box.append(text, input, actions);
    return input;
});
window.openNotify = async function (url) {
    try {
        const response = await fetch(url, {headers: {"X-Requested-With": "XMLHttpRequest"}});
        const html = await response.text();
        if ((response.headers.get("content-type") || "").includes("application/json")) {
            const data = JSON.parse(html);
            if (data.redirect) window.location.href = data.redirect;
            else showToast(data.message || "打开失败");
            return false;
        }
        const notifyPreview = document.createElement("div");
        notifyPreview.innerHTML = html;
        const username = notifyPreview.querySelector("[data-notify-username]")?.dataset.notifyUsername || "";
        openModal(username ? `私信 @${username}` : "私信", html);
        const textarea = modalBody?.querySelector("form")?.querySelector("textarea");
        textarea?.focus();
        textarea?.setSelectionRange(textarea.value.length, textarea.value.length);
    } catch (_) {
        showToast("打开失败");
    }
    return false;
};
const runPageFlash = () => {
    if (window.__pageFlash) showToast(window.__pageFlash);
};
if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", runPageFlash);
else runPageFlash();
const runSettingsUpdateCheck = () => {
    const marker = document.querySelector("[data-settings-update-check-url]");
    if (!marker) return;
    fetch(marker.dataset.settingsUpdateCheckUrl || "index.php?a=update&notice_check=1", {
        credentials: "same-origin",
        headers: {"Accept": "application/json", "X-Requested-With": "XMLHttpRequest"},
    }).then(response => response.json()).then(data => {
        const title = document.querySelector("[data-update-tool-title]");
        if (!data?.update_available || !title || title.querySelector(".settings-update-dot")) return;
        const dot = document.createElement("i");
        dot.className = "settings-update-dot";
        dot.title = "发现新版本";
        dot.setAttribute("aria-label", "发现新版本");
        title.appendChild(dot);
    }).catch(() => {});
};
if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", runSettingsUpdateCheck);
else runSettingsUpdateCheck();
const initTabBarWrap = () => {
    const bars = Array.from(document.querySelectorAll(".tab-bar"));
    if (!bars.length) return;
    const refresh = bar => {
        const tabs = Array.from(bar.querySelectorAll(":scope > .tab")).filter(tab => tab.getClientRects().length);
        tabs.forEach(tab => tab.classList.remove("tab-wrapped", "tab-line-start", "tab-line-end"));
        const first = tabs[0];
        if (!first) return;
        const firstTop = first.offsetTop;
        tabs.forEach((tab, index) => {
            const wrapped = tab.offsetTop > firstTop + 1;
            const previous = tabs[index - 1];
            const next = tabs[index + 1];
            tab.classList.toggle("tab-wrapped", wrapped);
            tab.classList.toggle("tab-line-start", Boolean(previous && tab.offsetTop > previous.offsetTop + 1));
            tab.classList.toggle("tab-line-end", !next || next.offsetTop > tab.offsetTop + 1);
        });
    };
    let queued = false;
    const schedule = () => {
        if (queued) return;
        queued = true;
        requestAnimationFrame(() => {
            queued = false;
            bars.forEach(refresh);
        });
    };
    schedule();
    window.addEventListener("resize", schedule);
    window.addEventListener("load", schedule, { once: true });
    document.fonts?.ready?.then(schedule);
    if ("ResizeObserver" in window) {
        const observer = new ResizeObserver(schedule);
        bars.forEach(bar => observer.observe(bar));
    }
};
if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", initTabBarWrap);
else initTabBarWrap();
function avatarSeed(seed) {
    const n = String(seed || "0").replace(/\D/g, "") || "0";
    const mod = [...n].reduce((r, d) => (r * 10 + Number(d)) % 48, 0);
    return String(mod || 48);
}
function avatarPickerStyle(p) {
    const s = p?.querySelector("select[name=avatar_style]");
    return s?.value || "dylan";
}
function avatarRemoteUrl(style, seed) {
    return "https://api.dicebear.com/10.x/" + encodeURIComponent(style) + "/svg?seed=" + encodeURIComponent(seed);
}
function avatarPickerUrl(p, seed) {
    const style = avatarPickerStyle(p);
    const normalizedSeed = avatarSeed(seed || p.dataset.seed || "0");
    if (p?.dataset.avatarLocalOnly === "1" && p.dataset.avatarBase) {
        return p.dataset.avatarBase + encodeURIComponent(style + "_" + normalizedSeed + ".svg");
    }
    return avatarRemoteUrl(style, normalizedSeed);
}
function setAvatarPickerImg(img, p, seed) {
    if (!img) return;
    img.onerror = null;
    img.src = avatarPickerUrl(p, seed);
}
function refreshAvatarPicker(p) {
    const k = p?.querySelector("input[name=avatar_seed]");
    const v = k?.value || "";
    const i = p?.querySelector(".avatar-picker-preview img");
    setAvatarPickerImg(i, p, v);
    p?.querySelectorAll(".avatar-option").forEach(b => {
        const seed = b.dataset.seed || "";
        const img = b.querySelector("img");
        setAvatarPickerImg(img, p, seed);
        b.classList.toggle("active", seed === v);
    });
}
function rebuildLocalAvatarPicker(p) {
    if (p?.dataset.avatarLocalOnly !== "1") return;
    const seeds = Array.from({length: 48}, (_, i) => String(i + 1));
    const options = p.querySelector(".avatar-options");
    const hidden = p.querySelector("input[name=avatar_seed]");
    if (!options || !hidden || !seeds.length) return;
    if (!seeds.includes(hidden.value)) hidden.value = seeds[0];
    options.innerHTML = "";
    for (const seed of seeds) {
        const button = document.createElement("button");
        button.className = "avatar-option" + (seed === hidden.value ? " active" : "");
        button.type = "button";
        button.dataset.seed = seed;
        const img = document.createElement("img");
        img.className = "avatar-img";
        img.alt = "";
        img.loading = "lazy";
        img.src = avatarPickerUrl(p, seed);
        button.appendChild(img);
        options.appendChild(button);
    }
}
document.addEventListener("change", e => {
    const p = e.target.closest(".avatar-picker");
    if (p) {
        if (e.target.matches("select[name=avatar_style]")) rebuildLocalAvatarPicker(p);
        refreshAvatarPicker(p);
    }
});
document.addEventListener("click", e => {
    const b = e.target.closest(".avatar-option");
    if (!b) return;
    const p = b.closest(".avatar-picker");
    const k = p?.querySelector("input[name=avatar_seed]");
    if (k) {
        k.value = b.dataset.seed || "";
        refreshAvatarPicker(p);
    }
});
document.addEventListener("change", async e => {
    const input = e.target.closest("[data-auto-submit]");
    if (!input) return;
    const form = input.closest("form");
    if (!form) return;
    const previous = input.checked;
    const body = new FormData(form);
    input.disabled = true;
    try {
        const response = await fetch(formActionUrl(form), {method: "POST", body, credentials: "same-origin", headers: {"X-Requested-With": "XMLHttpRequest"}});
        const data = await response.json();
        if (!data?.ok) throw new Error(data?.message || "保存失败");
        const cardId = form.querySelector("input[name=plugin_id]")?.value || "";
        const cardEl = cardId ? document.querySelector('[data-plugin-id="' + cardId + '"]') : null;
        if (typeof data.card === "string" && data.card !== "" && cardEl) {
            cardEl.outerHTML = data.card;
            if (data.summary) {
                const summaryEl = document.querySelector(".plugin-list-panel .admin-plugin-summary");
                if (summaryEl) summaryEl.outerHTML = data.summary;
            }
            syncPluginLocalFilterLink();
            applyPluginLocalFilter();
            showToast(data.message || "已保存");
            return;
        }
        const replaceTarget = form.dataset.replaceTarget || "";
        const replaceEl = replaceTarget ? form.closest(replaceTarget) : null;
        if (replaceEl && data.html) {
            replaceEl.outerHTML = data.html;
            showToast(data.message || "已保存");
            return;
        }
        showToast(data.message || "已保存");
    } catch (err) {
        input.checked = !previous;
        showToast(err.message || "保存失败");
    } finally {
        input.disabled = false;
    }
});
document.addEventListener("change", e => {
    const action = e.target.closest("[data-topic-action]");
    if (!action) return;
    const form = action.closest("form");
    form?.querySelectorAll("[data-topic-action-secondary]").forEach(field => {
        field.classList.toggle("is-hidden", field.dataset.topicActionSecondary !== action.value);
    });
});
document.addEventListener("change", e => {
    const select = e.target.closest("select[data-reply-actions]");
    if (!select) return;
    const form = select.closest("form");
    if (form) form.dataset.confirm = select.options[select.selectedIndex]?.dataset?.confirm || "";
});
function syncTopicExtensionFields(toggle) {
    const panel = toggle.closest("[data-topic-extension]");
    const fields = panel?.querySelector("[data-topic-extension-fields]");
    if (fields) fields.disabled = !toggle.checked;
}
document.addEventListener("change", e => {
    const toggle = e.target instanceof Element ? e.target.closest("[data-topic-extension-toggle]") : null;
    if (toggle instanceof HTMLInputElement) syncTopicExtensionFields(toggle);
});
document.addEventListener("click", e => {
    const swatch = e.target.closest("[data-topic-color]");
    if (!swatch) return;
    const wrap = swatch.closest("[data-topic-highlight-wrap]");
    const form = swatch.closest("form");
    const input = form?.querySelector("[data-topic-highlight-value]");
    if (!input || !wrap) return;
    input.value = swatch.dataset.topicColor || "";
    wrap.querySelectorAll("[data-topic-color]").forEach(btn => btn.classList.toggle("active", btn === swatch));
});
const initTopicExtensions = () => {
    document.querySelectorAll(".topic-extension").forEach(container => {
        if (container.dataset.extensionInit) return;
        const panels = Array.from(container.children).filter(el => el instanceof HTMLElement && (el.matches("[data-topic-extension]") || el.querySelector(":scope > details > summary")));
        if (!panels.length) return;
        container.dataset.extensionInit = "1";
        const cards = document.createElement("div");
        cards.className = "topic-extension-list";
        const form = document.createElement("div");
        form.className = "topic-extension-form";
        const select = (panel, card) => {
            const activate = !card.classList.contains("active");
            cards.querySelectorAll(".topic-extension-card").forEach(item => item.classList.remove("active"));
            panels.forEach(item => { item.hidden = true; });
            if (activate) {
                card.classList.add("active");
                panel.hidden = false;
                form.hidden = false;
            } else {
                form.hidden = true;
            }
        };
        let initial = null;
        panels.forEach(panel => {
            const summary = panel.querySelector("details > summary");
            const label = (summary?.querySelector("span")?.textContent || summary?.textContent || "扩展功能").trim() || "扩展功能";
            const card = document.createElement("button");
            card.type = "button";
            card.className = "topic-extension-card";
            const labelEl = document.createElement("span");
            labelEl.textContent = label;
            card.appendChild(labelEl);
            card.addEventListener("click", () => select(panel, card));
            cards.appendChild(card);
            const details = panel.querySelector(":scope > details");
            if (details) details.open = true;
            panel.hidden = true;
            form.appendChild(panel);
            const boxes = panel.querySelectorAll('input[type="checkbox"]');
            const enabled = panel.querySelector('input[type="checkbox"][data-topic-extension-toggle]:checked') || (boxes.length === 1 && boxes[0].checked ? boxes[0] : null);
            if (!initial && enabled) initial = { panel, card };
        });
        if (initial) select(initial.panel, initial.card);
        form.hidden = !initial;
        container.append(cards, form);
    });
};
window.addEventListener("DOMContentLoaded", () => {
    initTopicExtensions();
    document.querySelectorAll("[data-topic-action]").forEach(action => {
        action.dispatchEvent(new Event("change", {bubbles: true}));
    });
    document.querySelectorAll("input[data-topic-extension-toggle]").forEach(syncTopicExtensionFields);
});
document.addEventListener("click", e => {
    if (e.target?.closest("[data-modal-close]")) closeModal();
});
document.addEventListener("click", async e => {
    const link = e.target.closest("a[data-confirm]");
    if (!link) return;
    e.preventDefault();
    e.stopPropagation();
    if (await openConfirm(link.dataset.confirm || "确定操作？")) {
        window.location.href = link.href;
    }
});
document.addEventListener("click", e => {
    const quote = e.target.closest(".quote-reply");
    if (!quote) return;
    e.preventDefault();
    const textarea = document.querySelector("#reply textarea[name=body]");
    const panel = document.getElementById("reply");
    if (!textarea || !panel) {
        window.location.href = quote.href;
        return;
    }
    const floor = (quote.dataset.floor || "").trim();
    const marker = /^\d+$/.test(floor) && Number(floor) > 0 ? " #" + floor : "";
    const mention = "@" + (quote.dataset.username || "").trim() + marker + " ";
    if (!textarea.value.includes(mention)) {
        const prefix = textarea.value && !textarea.value.endsWith("\n") ? "\n" : "";
        textarea.value += prefix + mention;
    }
    panel.scrollIntoView({block:"center"});
    textarea.focus();
    textarea.setSelectionRange(textarea.value.length, textarea.value.length);
});
const injectOnDemandAssets = (css, js) => {
    const existingLinks = () => [...document.querySelectorAll('link[rel="stylesheet"][href]')].map(link => link.getAttribute("href"));
    const existingScripts = () => [...document.querySelectorAll("script[src]")].map(script => script.getAttribute("src"));
    if (css) {
        const tpl = document.createElement("template");
        tpl.innerHTML = css;
        const links = existingLinks();
        tpl.content.querySelectorAll('link[rel="stylesheet"][href]').forEach(link => {
            const href = link.getAttribute("href");
            if (!href || links.includes(href)) return;
            links.push(href);
            document.head.appendChild(link);
        });
    }
    if (js) {
        const tpl = document.createElement("template");
        tpl.innerHTML = js;
        const scripts = existingScripts();
        tpl.content.querySelectorAll("script").forEach(node => {
            const src = node.getAttribute("src");
            if (src && scripts.includes(src)) return;
            const script = document.createElement("script");
            if (src) {
                scripts.push(src);
                script.src = src;
                if (node.hasAttribute("defer")) script.defer = true;
            } else {
                script.textContent = node.textContent || "";
            }
            document.body.appendChild(script);
        });
    }
};
document.addEventListener("submit", async e => {
    if (e.defaultPrevented) return;
    if (window.bbs1AttachmentUpload?.isUploading(e.target)) {
        e.preventDefault();
        showToast("附件上传中");
        return;
    }
    const promptField = e.submitter?.dataset?.promptField || e.target?.dataset?.promptField || "";
    if (promptField) {
        e.preventDefault();
        e.stopPropagation();
        e.stopImmediatePropagation();
        const input = e.target.elements?.[promptField];
        const value = await openPrompt(e.submitter?.dataset?.promptMessage || e.target?.dataset?.promptMessage || "请输入", e.submitter?.dataset?.promptTitle || e.target?.dataset?.promptTitle || "请输入", e.submitter?.dataset?.promptValue || e.target?.dataset?.promptValue || input?.value || "1");
        if (value === null || value === false) return;
        if (input) input.value = value;
        markButtonPending(e.submitter || e.target.querySelector("button[type=submit],button:not([type]),input[type=submit]"));
        e.target.submit();
        return;
    }
    if (e.target?.dataset?.pluginUninstall === "1") {
        e.preventDefault();
        e.stopPropagation();
        e.stopImmediatePropagation();
        const result = await openPluginUninstallConfirm(e.target.dataset.confirm || "确定卸载插件？");
        if (!result) return;
        let input = e.target.elements?.keep_plugin_data;
        if (!input) {
            input = document.createElement("input");
            input.type = "hidden";
            input.name = "keep_plugin_data";
            e.target.appendChild(input);
        }
        input.value = result.keepData ? "1" : "0";
    } else if (e.target?.dataset?.pluginMarketInstall === "1") {
        e.preventDefault();
        e.stopPropagation();
        e.stopImmediatePropagation();
        const result = await openPluginMarketInstallConfirm(e.target.dataset.confirm || "确定安装插件？", e.target.dataset.pluginMarketAction || "安装");
        if (!result) return;
        let input = e.target.elements?.auto_enable;
        if (!input) {
            input = document.createElement("input");
            input.type = "hidden";
            input.name = "auto_enable";
            e.target.appendChild(input);
        }
        input.value = result.autoEnable ? "1" : "0";
    } else {
        const confirmMessage = e.submitter?.dataset?.confirm || e.target?.dataset?.confirm || "";
        if (confirmMessage) {
            e.preventDefault();
            e.stopPropagation();
            e.stopImmediatePropagation();
            if (!await openConfirm(confirmMessage)) return;
            if (e.target?.dataset?.noAjax === "1") {
                markButtonPending(e.submitter || e.target.querySelector("button[type=submit],button:not([type]),input[type=submit]"));
                e.target.submit();
                return;
            }
        }
    }
    const replyForm = e.target.closest(".ajax-reply-form");
    if (replyForm) {
        e.preventDefault();
        if (replyForm.dataset.submitting === "1") return;
        replyForm.dataset.submitting = "1";
        const button = e.submitter?.form === replyForm ? e.submitter : replyForm.querySelector("button[type=submit],button:not([type]),input[type=submit]");
        const status = replyForm.querySelector(".reply-status");
        const list = document.querySelector(".topic-post-list");
        const loadingText = button?.dataset?.loadingText || "";
        const buttonText = button?.textContent || "";
        if (button) {
            button.disabled = true;
            button.setAttribute("aria-busy", "true");
            if (loadingText) {
                button.textContent = loadingText;
            }
        }
        if (status) status.textContent = "提交中";
        try {
            window.bbs1AttachmentUpload?.beforeSubmit(replyForm);
            const response = await fetch(formActionUrl(replyForm), {method: "POST", body: new FormData(replyForm), headers: {"X-Requested-With": "XMLHttpRequest"}});
            const data = await response.json();
            if (!data.ok) throw new Error(data.message || "提交失败");
            window.bbs1AttachmentUpload?.afterSubmit();
            if (data.redirect) {
                window.location.href = data.redirect;
                return;
            }
            let reply = null;
            list?.querySelector(".empty-state")?.remove();
            if (data.html && list) {
                list.insertAdjacentHTML("beforeend", data.html);
                reply = list.lastElementChild?.matches(".post-entry") ? list.lastElementChild : null;
            }
            injectOnDemandAssets(data.assets_css, data.assets_js);
            const title = document.querySelector(".post-topic-title");
            const stats = title?.querySelector(".post-content-stats");
            if (title) {
                if (data.stats_html) {
                    if (stats) stats.outerHTML = data.stats_html;
                    else title.insertAdjacentHTML("beforeend", data.stats_html);
                } else if (stats) stats.remove();
            }
            replyForm.reset();
            if (window.turnstile && replyForm.querySelector(".cf-turnstile")) window.turnstile.reset(replyForm.querySelector(".cf-turnstile"));
            if (status) status.textContent = "已回复";
            if (data.tip) showToast(data.tip);
            document.dispatchEvent(new CustomEvent("bbs1:reply-saved", {detail: {form: replyForm, reply}}));
        } catch (err) {
            const message = err?.message || "提交失败";
            if (status) status.textContent = message;
            showToast(message);
            if (window.turnstile && replyForm.querySelector(".cf-turnstile")) window.turnstile.reset(replyForm.querySelector(".cf-turnstile"));
        } finally {
            delete replyForm.dataset.submitting;
            if (button) {
                button.disabled = false;
                button.removeAttribute("aria-busy");
                if (loadingText) {
                    button.textContent = buttonText;
                }
            }
        }
        return;
    }
    const notifyForm = e.target.closest(".notify-form");
    if (notifyForm) {
        e.preventDefault();
        const button = e.submitter?.form === notifyForm ? e.submitter : notifyForm.querySelector("button[type=submit],button:not([type]),input[type=submit]");
        const status = notifyForm.querySelector(".notify-status");
        if (button) {
            button.disabled = true;
            button.setAttribute("aria-busy", "true");
        }
        if (status) status.textContent = "发送中";
        try {
            const response = await fetch(formActionUrl(notifyForm), {method: "POST", body: new FormData(notifyForm), headers: {"X-Requested-With": "XMLHttpRequest"}});
            const data = await response.json();
            if (!data.ok) throw new Error(data.message || "发送失败");
            if (data.redirect) {
                window.location.href = data.redirect;
                return;
            }
            closeModal();
            showToast(data.tip || data.message || "已发送");
        } catch (err) {
            showToast(err?.message || "发送失败");
        } finally {
            if (button) {
                button.disabled = false;
                button.removeAttribute("aria-busy");
            }
            if (status) status.textContent = "";
        }
        return;
    }
    const form = e.target.closest("form");
    if (!form) return;
    const modalForm = form.closest("#notify-modal");
    if (form.dataset.noAjax === "1") {
        markButtonPending(e.submitter || form.querySelector("button[type=submit],button:not([type]),input[type=submit]"));
        return;
    }
    if ((form.method || "").toLowerCase() !== "post") return;
    e.preventDefault();
    const button = e.submitter || form.querySelector("button[type=submit],button:not([type]),input[type=submit]");
    const loadingText = button?.dataset?.loadingText || "";
    const buttonText = button?.textContent || "";
    const resetButton = () => {
        if (!button) return;
        button.disabled = false;
        button.removeAttribute("aria-busy");
        if (loadingText) {
            button.textContent = buttonText;
        }
    };
    if (button) {
        button.disabled = true;
        button.setAttribute("aria-busy", "true");
        if (loadingText) {
            button.textContent = loadingText;
        }
    }
    try {
        window.bbs1AttachmentUpload?.beforeSubmit(form);
        const body = new FormData(form);
        if (button?.name) body.append(button.name, button.value ?? "1");
        const response = await fetch(formActionUrl(form), {method: "POST", body, headers: {"X-Requested-With": "XMLHttpRequest"}});
        const text = await response.text();
        let data = null;
        try {
            data = JSON.parse(text);
        } catch (_) {}
        if (!data || typeof data !== "object" || Array.isArray(data)) {
            if (/^\s*</.test(text)) {
                takeOverResponsePage(response, text);
                return;
            }
            if (text.trim() === "") {
                window.location.reload();
                return;
            }
            throw new Error("操作失败");
        }
        if (!data.ok) throw new Error(data.message || "操作失败");
        window.bbs1AttachmentUpload?.afterSubmit();
        const successMessage = data.tip && data.tip !== data.message
            ? `${data.message || "操作完成"}，${data.tip}`
            : (data.message || data.tip || "操作完成");
        if (data.modal && typeof data.modal === "object") {
            openModal(data.modal.title || data.message || "提示", data.modal.html || "");
            resetButton();
            return;
        }
        if (modalForm) closeModal();
        const cardId = form.querySelector("input[name=plugin_id]")?.value || "";
        const cardEl = cardId ? document.querySelector('[data-plugin-id="' + cardId + '"]') : null;
        if (data.card !== undefined || data.removed) {
            if (data.removed) cardEl?.remove();
            else if (data.card && cardEl) cardEl.outerHTML = data.card;
            if (data.summary) {
                const summaryEl = document.querySelector(".plugin-list-panel .admin-plugin-summary");
                if (summaryEl) summaryEl.outerHTML = data.summary;
            }
            syncPluginLocalFilterLink();
            applyPluginLocalFilter();
            resetButton();
            showToast(successMessage);
            return;
        }
        const replaceTarget = form.dataset.replaceTarget || "";
        const replaceEl = replaceTarget ? (form.closest(replaceTarget) || document.querySelector(replaceTarget)) : null;
        if (data.refresh && replaceEl) {
            try {
                const panelResponse = await fetch(window.location.href, {credentials: "same-origin"});
                const panelDoc = new DOMParser().parseFromString(await panelResponse.text(), "text/html");
                const panel = panelDoc.querySelector(replaceTarget);
                if (panel) replaceEl.outerHTML = panel.outerHTML;
            } catch (_) {}
            if (!replaceEl || replaceEl.isConnected) resetButton();
            showToast(successMessage);
            return;
        }
        showToast(successMessage);
        if (replaceEl && data.html) {
            replaceEl.outerHTML = data.html;
            return;
        }
        const removeTarget = form.dataset.removeTarget || "";
        const removeEl = removeTarget ? form.closest(removeTarget) : null;
        if (removeEl) {
            removeEl.remove();
            return;
        }
        if (data.redirect) setTimeout(() => { window.location.href = data.redirect; }, 800);
    } catch (err) {
        showToast(err?.message || "操作失败");
        if (window.turnstile && form.querySelector(".cf-turnstile")) window.turnstile.reset(form.querySelector(".cf-turnstile"));
        resetButton();
    }
});
window.addEventListener("load", () => {
    const shareForm = document.querySelector("form[data-plugin-share-auto='1']");
    if (shareForm) {
        shareForm.submit();
        return;
    }
    const replyId = new URLSearchParams(window.location.search).get("replyid") || "";
    const floor = new URLSearchParams(window.location.search).get("floor") || "";
    const target = /^\d+$/.test(replyId) ? document.getElementById("post-" + replyId) : (/^\d+$/.test(floor) ? document.querySelector('[data-floor="' + floor + '"]') : null);
    if (target) target.scrollIntoView({block:"center"});
});

(() => {
    const state = { menu: null, toggle: null, timer: null, hover: window.matchMedia && window.matchMedia("(hover: hover) and (pointer: fine)").matches };
    const closeMenu = () => {
        if (state.timer) { window.clearTimeout(state.timer); state.timer = null; }
        if (!state.menu) return;
        state.menu.classList.remove("is-open");
        state.menu.hidden = true;
        if (state.toggle) state.toggle.setAttribute("aria-expanded", "false");
        state.menu = null;
        state.toggle = null;
    };
    const scheduleClose = () => {
        if (state.timer) window.clearTimeout(state.timer);
        state.timer = window.setTimeout(closeMenu, 140);
    };
    const cancelClose = () => {
        if (state.timer) { window.clearTimeout(state.timer); state.timer = null; }
    };
    const placeMenu = (menu, toggle) => {
        const rect = toggle.getBoundingClientRect();
        const width = menu.offsetWidth;
        const height = menu.offsetHeight;
        let left = Math.round(rect.right - width);
        if (left + width > window.innerWidth - 8) left = window.innerWidth - 8 - width;
        if (left < 8) left = 8;
        let top = Math.round(rect.bottom + 6);
        if (height > 0 && top + height > window.innerHeight - 8 && rect.top - 6 - height > 8) top = Math.round(rect.top - 6 - height);
        menu.style.left = left + "px";
        menu.style.top = top + "px";
    };
    const openMenu = (menu, toggle) => {
        closeMenu();
        menu.hidden = false;
        menu.classList.add("is-open");
        toggle.setAttribute("aria-expanded", "true");
        state.menu = menu;
        state.toggle = toggle;
        placeMenu(menu, toggle);
    };
    const menuOf = toggle => toggle.parentElement ? toggle.parentElement.querySelector(".post-ops-menu") : null;
    const copyFallback = text => {
        const area = document.createElement("textarea");
        area.value = text;
        area.setAttribute("readonly", "");
        area.style.position = "fixed";
        area.style.top = "-1000px";
        document.body.appendChild(area);
        area.select();
        let ok = false;
        try { ok = document.execCommand("copy"); } catch (err) { ok = false; }
        document.body.removeChild(area);
        return ok;
    };
    const copyLink = item => {
        const label = item.querySelector("span") || item;
        const original = label.textContent;
        const finish = ok => {
            label.textContent = ok ? "已复制" : "复制失败";
            window.setTimeout(() => {
                closeMenu();
                label.textContent = original;
            }, ok ? 800 : 1200);
        };
        let url = item.getAttribute("data-post-ops-copy") || "";
        try { url = new URL(url, window.location.href).href; } catch (err) { url = window.location.href; }
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(url).then(() => finish(true), () => finish(copyFallback(url)));
            return;
        }
        finish(copyFallback(url));
    };
    document.addEventListener("click", e => {
        const copy = e.target.closest("[data-post-ops-copy]");
        if (copy) {
            copyLink(copy);
            return;
        }
        const toggle = e.target.closest(".post-ops-toggle");
        if (toggle) {
            const menu = menuOf(toggle);
            if (menu) {
                if (state.menu === menu) closeMenu(); else openMenu(menu, toggle);
            }
            return;
        }
        closeMenu();
    });
    document.addEventListener("mouseover", e => {
        if (!state.hover) return;
        if (e.target.closest(".post-ops-menu")) {
            cancelClose();
            return;
        }
        const toggle = e.target.closest(".post-ops-toggle");
        if (toggle) {
            const menu = menuOf(toggle);
            if (menu) {
                cancelClose();
                if (state.menu !== menu) openMenu(menu, toggle);
            }
            return;
        }
        scheduleClose();
    });
    document.addEventListener("keydown", e => {
        if (e.key === "Escape") closeMenu();
    });
    window.addEventListener("scroll", closeMenu, { passive: true });
    window.addEventListener("resize", closeMenu);
})();

window.bbs1 = Object.assign(window.bbs1 || {}, {
    showToast,
    openModal,
    closeModal,
    openConfirm,
    openPrompt,
    openNotify: window.openNotify,
    formActionUrl,
    markButtonPending,
});

(function () {
    var root = document.querySelector("[data-plugin-resource-page]");
    if (!root) return;
    var formatSize = function (bytes) {
        var units = ["B", "KB", "MB", "GB"];
        var value = Number(bytes) || 0;
        var unit = 0;
        while (value >= 1024 && unit < units.length - 1) { value /= 1024; unit++; }
        return (unit === 0 ? String(Math.round(value)) : value.toFixed(value >= 10 ? 1 : 2)) + " " + units[unit];
    };
    Array.prototype.forEach.call(root.querySelectorAll("[data-plugin-resource-drop]"), function (drop) {
        var input = drop.querySelector("[data-plugin-resource-input]");
        if (!input) return;
        var title = drop.querySelector("[data-plugin-resource-drop-title]");
        var name = drop.querySelector("[data-plugin-resource-drop-name]");
        var defaultTitle = title ? title.textContent : "";
        var defaultName = name ? name.textContent : "";
        var setFiles = function (files) {
            if (!files || !files.length) {
                if (title) title.textContent = defaultTitle;
                if (name) name.textContent = defaultName;
                drop.classList.remove("is-ready");
                return;
            }
            var total = 0;
            Array.prototype.forEach.call(files, function (file) { total += file.size; });
            if (title) title.textContent = files.length === 1 ? files[0].name : files.length + " 个文件";
            if (name) name.textContent = formatSize(total);
            drop.classList.add("is-ready");
        };
        input.addEventListener("change", function () { setFiles(input.files); });
        ["dragenter", "dragover"].forEach(function (type) {
            drop.addEventListener(type, function (event) {
                event.preventDefault();
                drop.classList.add("is-dragover");
            });
        });
        drop.addEventListener("dragleave", function (event) {
            if (!drop.contains(event.relatedTarget)) drop.classList.remove("is-dragover");
        });
        drop.addEventListener("drop", function (event) {
            event.preventDefault();
            drop.classList.remove("is-dragover");
            var files = event.dataTransfer && event.dataTransfer.files;
            if (!files || !files.length) return;
            try { input.files = files; } catch (error) {}
            setFiles(files);
        });
    });
    var search = root.querySelector("[data-plugin-resource-search]");
    var count = root.querySelector("[data-plugin-resource-count]");
    var groups = root.querySelectorAll("[data-resource-group]");
    var empty = root.querySelector("[data-plugin-resource-filter-empty]");
    var more = root.querySelector("[data-plugin-resource-more]");
    if (search) {
        var filter = function () {
            var query = search.value.trim().toLowerCase();
            var visible = 0;
            Array.prototype.forEach.call(groups, function (group) {
                var rows = group.querySelectorAll("[data-resource-file]");
                var shown = 0;
                Array.prototype.forEach.call(rows, function (row) {
                    var match = query === "" || (row.getAttribute("data-resource-path") || "").indexOf(query) !== -1;
                    row.hidden = !match;
                    if (match) shown++;
                });
                group.hidden = shown === 0;
                visible += shown;
            });
            if (empty) empty.hidden = !(query !== "" && visible === 0);
            if (more) more.hidden = query !== "";
            if (count) count.textContent = query === "" ? (count.getAttribute("data-total") || String(visible)) + " 个文件" : visible + " 个匹配";
        };
        search.addEventListener("input", filter);
        search.addEventListener("keydown", function (event) {
            if (event.key === "Escape" && search.value !== "") {
                search.value = "";
                filter();
                event.preventDefault();
            }
        });
    }
})();
