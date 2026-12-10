var ws;
var adblocked = undefined;
var zkbVersionCheckTimeout = null;
var prepTippyTimeout = null;
var keyboardGoTimer = null;
var keyboardGoPending = false;
var keyboardGoToast = null;
var keyboardSelectedKillID = null;
window.zkbFavorites = window.zkbFavorites || [];

window.onerror = function (message, source, lineno, colno, error) {
	console.error("Global error:", message, error);
};

const pendingDailyAsyncControllers = new Set();
const pendingDailyAsyncTimeouts = new Set();

function showModal(selector) {
    const modalEl = document.querySelector(selector);
    if (!modalEl) return;

    if (!window.bootstrap || !window.bootstrap.Modal) {
        console.error('Bootstrap Modal API unavailable for selector:', selector);
        return;
    }

    const modalInstance = bootstrap.Modal.getOrCreateInstance(modalEl);
    modalInstance.show();
}

$(document).ready(function () {	
	setTime();
	setInterval(hamsterNoZkill, 5 * 60 * 1000);

    refreshNavbarTracker();
    initSpaNavigation();
    scheduleVersionCheck();

    // autocomplete
    $('#searchbox').zz_search( function(data, event) { if (event) event.preventDefault(); return navigateTo('/' + data.type + '/' + data.id + '/'); } );
    $('#searchbox').on('paste.zkb-killmail', function() {
        setTimeout(function() { submitSearchboxKillmail(); }, 1);
    }).on('keydown.zkb-killmail', function(event) {
        if (event.key === 'Enter' && submitSearchboxKillmail()) event.preventDefault();
    });

    // prevent firing of window.location in table rows if a link is clicked directly
    $('.killListRow a').click(function(e) {
        e.stopPropagation();
    });


    // See if we are embedded in an iframe on another website perhaps?
    if (top !== self) {
        showModal('#iframed');
    }

    // Send that ESI URL to the parser, allows the website to parse the killmail so that
    // it is ready for the user when they click submit
    $("#killmailurl").bind('paste', function(event) {
        setTimeout(sendCrestUrl, 1);
    });
    $('#postExternalMail').on('click', pasteCrestUrl)

    addKillListClicks();

    $(document).on('keypress', checkForSearchKey);
    $(document).on('keydown', handleKeyboardShortcut);
    $(document).on('change', '#keyboardShortcutsEnabled', keyboardShortcutsEnabledChange);
    $(document).on('change', '#compactView', compactViewChange);
    $('#compactView').prop('checked', document.documentElement.classList.contains('zkb-compact'));
    $(document).on('change input', '#dls-slider, #login-delay-slider', updateDLS);
    $(document).on('click touchstart mousedown', '#dls-slider, #login-delay-slider', stopPropagation);
    $(document).on('click', 'a[href^="/ccpoauth2/"]:not([href^="/ccpoauth2-"])', interceptLoginClick);
    $(document).on('click', 'a[href^="/account/tracker/"]', handleTrackerClick);
    $(document).on('click', '[data-zkb-close-tooltip]', closeLegacyTooltipClick);
    $(document).on('click', '[data-zkb-sort-column]', sortItemTableClick);
    $(document).on('click', '[data-zkb-stat-range]', statRangeClick);
    $(document).on('click', '[data-zkb-favorite-kill]', favoriteKillClick);
    $(document).on('click', '[data-zkb-sponsor-url]', sponsorClick);
    $(document).on('click', '[data-zkb-save-fitting]', saveFittingClick);
    $(document).on('click', '[data-zkb-select-on-click]', selectOnClick);
    $(document).on('click', '[data-zkb-copy-fitting-export]', copyFittingExportClick);
    $(document).on('click', '[data-zkb-copy-link]', copyLinkClick);
    $(document).on('click', '[data-zkb-history-back]', historyBackClick);
    $(document).on('click', '[data-zkb-ingame-link-src]', ingameLinkClick);
    $(document).on('click', '[data-zkb-show-grouping]', showGroupingClick);
    $(document).on('click mouseover', '[data-zkb-load-remaining-pilots]', loadRemainingPilotsTrigger);
    $(document).on('click', '[data-zkb-sponsor-slider]', sponsorSliderClick);
    $(document).on('click', '[data-zkb-login-required]', loginRequiredClick);
    $(document).on('click', '[data-zkb-comment-upvote]', commentUpVoteClick);
    $(document).on('click', '[data-zkb-related-kill]', relatedKillRowClick);
    $(document).on('submit', 'form[action^="/ccpoauth2/"]', interceptLoginSubmit);
    $(document).on('submit', 'form[action="/post/"]', postKillmailSubmit);
    $(document).on('submit', 'form[data-zkb-confirm]', confirmSubmit);
    $(document).on('change', '#login-scope-all', loginScopeAllChange);
    $(document).on('change', '#loginOptionsModal .login-scope', syncLoginScopeAllCheckbox);
    $('#continueLoginWithOptions').on('click', continueLoginWithOptions);
    updateDLS.call($('#dls-slider'));
    document.addEventListener("pointerdown", hideTransientTooltips, true);
    document.addEventListener("keydown", function(event) {
        if (event.key === "Escape") hideTransientTooltips();
    }, true);
    window.addEventListener("pagehide", hideTransientTooltips);

    // setup websocket with callbacks
    //if (start_websocket) startWebSocket();
    if (entityType != 'none') {
        statsboxUpdate({type: (entityType == 'label' ? entityType : entityType + "ID"), id: entityID});
    }

	try {
		$(".datatable").DataTable();
	} catch (e) {
		console.error("Failed to initialize datatables:", e);
	}

    // Prep comments, if the page has the function for them
    if (typeof prepComments === "function") prepComments();

    // For named anchors with the hrefit classname, make it a link as well
    $(".hrefit").each(function() {
        t = $(this);
        var anchorName = (t.attr('name') || '').replace(/[^A-Za-z0-9_\-:\.]/g, '');
        t.attr('href', '#' + anchorName);
    });
    loadFetchmeKillRows();
    setTimeout(fixCCPsBrokenImages, 1000);

    assignRowColor();
    doFormats();
    $(document).ajaxComplete(doFormats);
    loadDailyAsyncParts();

    // Anything that has a raw value to it will be able to be copied to the clipboard
	$("[raw], [data-raw]").click(copyToClipboard);
	
	$("label[for]").on("click", () => { $(window).focus(); })
	setTimeout(prepTippy, 1);
});

function initPageContent() {
    try {
        $(".datatable").not(".dataTable").DataTable();
    } catch (e) {
        console.error("Failed to initialize datatables:", e);
    }

    if (typeof prepComments === "function") prepComments();
    addKillListClicks();
    assignRowColor();
    doFormats();
    loadFetchmeKillRows();
    loadDailyAsyncParts();
    loadHomeKillListIfNeeded();
    applyFavoriteStars();
    $("[raw], [data-raw]").off("click.zkb-copy").on("click.zkb-copy", copyToClipboard);
    setTimeout(fixCCPsBrokenImages, 1000);
    setTimeout(prepTippy, 1);
}

function loadDailyAsyncParts() {
    document.querySelectorAll(".daily-async").forEach(function (root) {
        let base = root.getAttribute("data-base") || "";
        if (base === "") return;
        if (!root.getAttribute("data-hash-applied") && window.location.hash) {
            const hash = decodeURIComponent(window.location.hash.replace(/^#/, ""));
            let token = hash;
            let zoom = token.charAt(0) === "z";
            if (zoom) token = token.substring(1);
            let side = token.charAt(0) === "l" ? "losses" : "kills";
            if (side === "losses") token = token.substring(1);
            if (token.charAt(0) === "i" || token.charAt(0) === "p") token = token.substring(1);
            if (token === "all" || /^\d{4}$/.test(token) || /^\d{4}-\d{2}$/.test(token) || /^\d{4}-\d{2}-\d{2}$/.test(token) || /^\d{4}-\d{2}-\d{2}\.\.\d{4}-\d{2}-\d{2}$/.test(token)) {
                if (/^\d{4}$/.test(token)) token = token + "-01-01.." + token + "-12-31";
                if (/^\d{4}-\d{2}$/.test(token)) {
                    const parts = token.split("-");
                    token = token + "-01.." + token + "-" + new Date(parseInt(parts[0], 10), parseInt(parts[1], 10), 0).getDate();
                }
                const url = new URL(base, window.location.origin);
                url.searchParams.set("side", side);
                url.searchParams.set("days", token);
                if (zoom && token !== "all" && token.indexOf("..") !== -1) url.searchParams.set("graph", token);
                base = url.pathname + url.search;
                root.setAttribute("data-base", base);
            }
            root.setAttribute("data-hash-applied", "1");
        }
        const reservedHeight = parseInt(root.getAttribute("data-reserved-height") || "0", 10);
        if (reservedHeight > 0 && root.getAttribute("data-height-locked") !== "1") {
            root.style.minHeight = Math.max(reservedHeight, root.offsetHeight || 0, root.scrollHeight || 0) + "px";
            root.setAttribute("data-height-locked", "1");
        }
        const settleHeight = function () {
            const parts = root.querySelectorAll(".daily-async-part");
            const pending = root.querySelectorAll(".daily-async-part:not([data-loaded='1'])");
            if (parts.length > 0 && pending.length == 0) {
                root.style.minHeight = Math.max(root.offsetHeight || 0, root.scrollHeight || 0) + "px";
            }
        };
        root.querySelectorAll(".daily-async-part").forEach(function (target) {
            if (target.getAttribute("data-loaded") === "1" || target.getAttribute("data-loading") === "1") return;
            target.setAttribute("data-loading", "1");
            target.setAttribute("aria-busy", "true");
            const loadingTimer = setTimeout(function () {
                target.setAttribute("data-show-loading", "1");
            }, 300);
            const part = encodeURIComponent(target.getAttribute("data-part") || "");
            let url = base.indexOf("{part}") !== -1 ? base.replace("{part}", part) : base + "&part=" + part;
            if (target.getAttribute("data-group")) url += (url.indexOf("?") === -1 ? "?" : "&") + "group=" + encodeURIComponent(target.getAttribute("data-group"));

            const load = function () {
                if (!target.isConnected) return;

                const controller = new AbortController();
                pendingDailyAsyncControllers.add(controller);
                fetch(url, { credentials: "same-origin", headers: { "X-Requested-With": "XMLHttpRequest" }, signal: controller.signal }).then(function (response) {
                    if (response.status === 202) {
                        const timeoutID = setTimeout(function () {
                            pendingDailyAsyncTimeouts.delete(timeoutID);
                            load();
                        }, 1500);
                        pendingDailyAsyncTimeouts.add(timeoutID);
                        return null;
                    }
                    if (!response.ok) throw new Error("daily query failed");
                    return response.text();
                }).then(function (html) {
                    if (html !== null) {
                        clearTimeout(loadingTimer);
                        const minHeight = Math.max(target.offsetHeight || 0, target.scrollHeight || 0);
                        if (minHeight > 0) target.style.minHeight = minHeight + "px";
                        target.innerHTML = html;
                        executeInsertedScripts(target);
                        loadFetchmeKillRows();
                        const loadedHeight = Math.max(target.offsetHeight || 0, target.scrollHeight || 0);
                        if (loadedHeight > minHeight) target.style.minHeight = loadedHeight + "px";
                        target.setAttribute("data-loaded", "1");
                        target.removeAttribute("data-loading");
                        target.removeAttribute("data-show-loading");
                        target.setAttribute("aria-busy", "false");
                        doFormats();
                        setTimeout(prepTippy, 1);
                        settleHeight();
                    }
                }).catch(function () {
                    if (controller.signal.aborted || !target.isConnected) return;
                    clearTimeout(loadingTimer);
                    target.removeAttribute("data-loading");
                    target.removeAttribute("data-show-loading");
                    target.setAttribute("aria-busy", "false");
                    setTimeout(function () {
                        target.removeAttribute("data-loaded");
                        loadDailyAsyncParts();
                    }, 3000);
                }).finally(function () {
                    pendingDailyAsyncControllers.delete(controller);
                });
            };

            load();
        });
    });
}

function executeInsertedScripts(root) {
    if (!root) return;

    root.querySelectorAll("script").forEach(function (oldScript) {
        const script = document.createElement("script");
        for (const attr of oldScript.attributes) script.setAttribute(attr.name, attr.value);
        script.text = oldScript.text || oldScript.textContent || "";
        oldScript.replaceWith(script);
    });
}

window.zkbExecuteInsertedScripts = executeInsertedScripts;

function scheduleVersionCheck() {
    if (zkbVersionCheckTimeout) clearTimeout(zkbVersionCheckTimeout);

    const delay = (300 + Math.floor(Math.random() * 601)) * 1000;
    zkbVersionCheckTimeout = setTimeout(checkSiteVersion, delay);
}

async function checkSiteVersion() {
    try {
        const response = await fetch('/api/version/', {
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json'
            }
        });

        if (!response.ok) throw new Error("Unexpected status " + response.status);

        const data = await response.json();
        if (data && data.version && typeof zkbVersion !== "undefined" && data.version !== zkbVersion) {
            window.location.reload();
            return;
        }
    } catch (error) {
        console.error("Version check failed:", error);
    }

    scheduleVersionCheck();
}

function refreshNavbarTracker() {
    if (!navbar) return;
    const trackerDropdown = $('#tracker-dropdown');
    if (trackerDropdown.length == 0) return;

    trackerDropdown.load('/navbar/');
}

async function handleTrackerClick(event) {
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;

    const match = this.pathname.match(/^\/account\/tracker\/([^/]+)\/(\d+)\/(add|remove)\/$/);
    if (!match) return;

    event.preventDefault();

    const link = $(this);
    if (link.data("tracker-pending")) return;
    link.data("tracker-pending", true);

    try {
        const response = await fetch(this.href, {
            method: "GET",
            credentials: "same-origin",
            headers: {
                "Accept": "application/json",
                "X-Requested-With": "XMLHttpRequest"
            }
        });

        if (!response.ok) throw new Error("Unexpected status " + response.status);

        const data = await response.json();
        if (!data.success) {
            showToast(data.message || "Unable to update tracker. Please try again.", 5000);
            return;
        }

        updateTrackerState(data.type, data.id, data.action);
        applyTrackerControls();
        refreshNavbarTracker();
        if (data.action === "remove") {
            $('[data-tracker-row="' + data.type + '-' + data.id + '"]').fadeOut(150, function() {
                $(this).remove();
            });
        }
        showToast(data.message || "Tracker updated.", 5000);
    } catch (error) {
        console.error("Failed to update tracker:", error);
        showToast("Unable to update tracker. Please try again.", 5000);
    } finally {
        link.data("tracker-pending", false);
    }
}

function updateTrackerState(type, id, action) {
    const trackerState = window.zkbTrackerState;
    if (!trackerState || !trackerState.loggedIn) return;

    id = Number(id);
    trackerState.tracked = trackerState.tracked || {};
    trackerState.tracked[type] = (trackerState.tracked[type] || []).map(Number);

    if (action === "add" && !trackerState.tracked[type].includes(id)) {
        trackerState.tracked[type].push(id);
    } else if (action === "remove") {
        trackerState.tracked[type] = trackerState.tracked[type].filter(function(trackedId) {
            return trackedId !== id;
        });
    }
}

function applyTrackerControls() {
    const trackerControls = $("#tracker-add, #tracker-none, [id^='tracker-remove-']");
    if (trackerControls.length == 0) return;

    trackerControls.addClass("d-none");

    const trackerState = window.zkbTrackerState;
    if (!trackerState || !trackerState.loggedIn) {
        $("#tracker-none").removeClass("d-none");
        return;
    }

    let showAdd = true;
    const tracked = trackerState.tracked || {};
    Object.keys(tracked).forEach(function(type) {
        (tracked[type] || []).forEach(function(id) {
            showAdd = showAdder(showAdd, type, id, trackerState.trackNotification);
        });
    });

    $("#tracker-remove-character-" + trackerState.characterID).remove();
    $("#tracker-remove-corporation-" + trackerState.corporationID).remove();
    if (trackerState.allianceID > 0) $("#tracker-remove-alliance-" + trackerState.allianceID).remove();

    if (showAdd) $("#tracker-add").removeClass("d-none");
}

function loadFetchmeKillRows() {
    $(".fetchme").each(function() {
        const row = $(this);
        if (row.attr("data-fetching") === "true") return;
        row.attr("data-fetching", "true");
        loadKillRow(row.attr("data-kill-id") || row.attr("killID"), row.attr("data-row-url") || "");
    });
}

function loadHomeKillListIfNeeded() {
    if (window.location.pathname !== "/") return;
    if (!document.getElementById("kms_loading")) return;
    if (!document.getElementById("killmailstobdy")) return;

    fetch("/cache/tagged/killlist/?u=/")
        .then(response => {
            if (!response.ok) throw new Error("Unexpected status " + response.status);
            const contentType = response.headers.get("content-type") || "";
            if (!contentType.includes("application/json")) throw new Error("Unexpected content type " + contentType);
            return response.json();
        })
        .then(data => prepKills(data))
        .catch(error => console.error("Failed to load home kill list!", error));
}

let spaAbortController = null;
let spaScrollSaveTimeout = null;
let spaRenderedURL = window.location.href;
let spaRenderedHash = window.location.hash || "";
let spaNavigationGeneration = 0;
const pendingLittleKills = [];
let pendingLittleKillTimeout = null;
let pendingLittleKillRequest = null;
const spaLoadedScripts = new Set(Array.from(document.scripts)
    .map(script => script.src)
    .filter(Boolean)
    .map(normalizeAssetURL));
const spaLoadedStyles = new Set(Array.from(document.querySelectorAll('link[rel="stylesheet"]'))
    .map(link => link.href)
    .filter(Boolean)
    .map(normalizeAssetURL));

function clearPendingLittleKillLoads() {
    pendingLittleKills.length = 0;
    clearTimeout(pendingLittleKillTimeout);
    pendingLittleKillTimeout = null;
    if (pendingLittleKillRequest) pendingLittleKillRequest.abort();
    pendingLittleKillRequest = null;
}

function clearPendingDailyAsyncLoads() {
    pendingDailyAsyncControllers.forEach(function(controller) {
        controller.abort();
    });
    pendingDailyAsyncControllers.clear();
    pendingDailyAsyncTimeouts.forEach(function(timeoutID) {
        clearTimeout(timeoutID);
    });
    pendingDailyAsyncTimeouts.clear();
}

function initSpaNavigation() {
    if (!window.history || !window.fetch || !window.DOMParser) return;

    if ("scrollRestoration" in window.history) window.history.scrollRestoration = "manual";
    window.history.replaceState(getSpaHistoryState(), document.title, window.location.href);
    if (window.location.hash) requestAnimationFrame(() => scrollToHash(window.location.hash));

    $(document).on("click", "a[href]", function(event) {
        if (isAsearchDrillDownClick(this)) return;
        if (!shouldSpaNavigate(event, this)) return;

        event.preventDefault();
        spaNavigate(this.href, true);
    });

    window.addEventListener("popstate", handleSpaLocationEvent);
    window.addEventListener("hashchange", handleSpaLocationEvent);

    window.addEventListener("scroll", scheduleSpaScrollSave, { passive: true });
}

function handleSpaLocationEvent(event) {
    if (event.type === "hashchange") {
        if ((window.location.hash || "") === spaRenderedHash) return;
        spaRenderedHash = window.location.hash || "";
        $(document).trigger("zkb:spa:hashchange", [event]);
        return;
    }

    $(document).trigger("zkb:spa:popstate", [event]);
    if ((window.location.hash || "") !== spaRenderedHash) {
        spaRenderedHash = window.location.hash || "";
        $(document).trigger("zkb:spa:hashchange", [event]);
    }
    if (!event.state || !event.state.zkbSpa) return;
    if (isSpaRenderedURL(window.location.href)) return;
    spaNavigate(window.location.href, false, event.state);
}

function setSpaHash(hash, baseUrl) {
    hash = hash || "";
    const url = (baseUrl || (window.location.pathname + window.location.search)) + hash;
    if (!window.history || !window.history.pushState) {
        window.location.hash = hash;
        return;
    }
    window.history.pushState(window.history.state || {}, document.title, url);
    spaRenderedHash = hash;
    $(document).trigger("zkb:spa:hashchange", [null]);
}

window.zkbSetSpaHash = setSpaHash;

function shouldSpaNavigate(event, anchor) {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return false;
    if (anchor.target && anchor.target !== "_self") return false;
    if (anchor.hasAttribute("download") || anchor.hasAttribute("onclick")) return false;
    if (anchor.getAttribute("data-bs-toggle") || anchor.getAttribute("data-spa") === "off") return false;

    const href = anchor.getAttribute("href") || "";
    if (href === "" || href === "#" || href.startsWith("#")) return false;
    if (/^(mailto:|tel:|javascript:)/i.test(href)) return false;

    let url;
    try {
        url = new URL(anchor.href, window.location.href);
    } catch (e) {
        return false;
    }

    if (url.origin !== window.location.origin) return false;
    if (url.pathname === window.location.pathname && url.search === window.location.search) return false;
    if (url.hash && anchor.pathname === window.location.pathname && anchor.search === window.location.search) return false;
    if (!url.pathname.endsWith("/")) return false;
    if (/\.(?:css|js|json|xml|txt|ico|png|jpg|jpeg|gif|webp|svg|html)$/i.test(url.pathname)) return false;

    return !isSpaExcludedPath(url.pathname);
}

function isAsearchDrillDownClick(anchor) {
    return !!(
        document.getElementById("asearchcontent") &&
        anchor.closest("#clickablecontent") &&
        document.getElementById("clickToDigCheckbox") &&
        document.getElementById("clickToDigCheckbox").checked
    );
}

function isSpaExcludedPath(pathname) {
    const excludedPrefixes = [
        "/api/",
        "/cache/",
        "/account/logout/",
        "/account/tracker/",
        "/asearchsaved/",
        "/brsave/",
        "/ccp",
        "/ccpoauth2",
        "/crestmail/",
        "/logout/",
        "/navbar/",
        "/sponsor/"
    ];

    if (excludedPrefixes.some(prefix => pathname.startsWith(prefix))) return true;
    return /^\/kill\/\d+\/redirect\//.test(pathname);
}

async function spaNavigate(href, pushState, historyState) {
    const targetURL = new URL(href, window.location.href);
    let contentSwapped = false;
    if (pushState) saveSpaScrollPosition();
    hideTransientTooltips();
    spaNavigationGeneration++;
    clearPendingLittleKillLoads();
    clearPendingDailyAsyncLoads();

    if (spaAbortController) spaAbortController.abort();
    spaAbortController = new AbortController();

    try {
        const response = await fetch(targetURL.href, {
            method: "GET",
            credentials: "same-origin",
            headers: {
                "X-Requested-With": "XMLHttpRequest"
            },
            signal: spaAbortController.signal
        });

        if (!response.ok || response.redirected) return fullNavigate(targetURL.href);

        const html = await response.text();
        const doc = new DOMParser().parseFromString(html, "text/html");
        if (!await renderSpaDocument(doc, targetURL, pushState, historyState)) return fullNavigate(targetURL.href);
        contentSwapped = true;
    } catch (e) {
        if (e.name === "AbortError") return;
        console.error("SPA navigation failed:", e);
        if (contentSwapped || e.zkbContentSwapped) {
            spaRenderedURL = window.location.href;
            spaRenderedHash = window.location.hash || "";
            return;
        }
        fullNavigate(targetURL.href);
    }
}

async function renderSpaDocument(doc, targetURL, pushState, historyState) {
    let contentSwapped = false;

    try {
        targetURL = new URL(targetURL, window.location.href);
        const nextContent = doc.querySelector("#zkb-page-content");
        const currentContent = document.querySelector("#zkb-page-content");

        if (!nextContent || !currentContent) return false;

        const nextModals = doc.querySelector("#zkb-page-modals");
        const currentModals = document.querySelector("#zkb-page-modals");

        document.title = doc.title || document.title;
        updateHeadLink("canonical", doc);
        updateHeadMeta("description", doc);
        syncSpaHeadExtras(doc);
        await loadSpaHeadStylesheets(doc);

        if (pushState && !isSpaRenderedURL(targetURL.href)) {
            window.history.pushState(getSpaHistoryState({ scrollX: 0, scrollY: 0 }), document.title, targetURL.href);
        }

        clearSpaPageHelpers();
        destroyTooltipsIn(currentContent);
        if (currentModals) destroyTooltipsIn(currentModals);
        if ($.fn.dataTable) {
            $(currentContent).find(".datatable").each(function () {
                if ($.fn.dataTable.isDataTable(this)) $(this).DataTable().destroy();
            });
        }
        copyAttributes(nextContent, currentContent);
        currentContent.innerHTML = nextContent.innerHTML;
        if (nextModals && currentModals) currentModals.innerHTML = nextModals.innerHTML;
        contentSwapped = true;
        syncPageGlobals(currentContent);
        syncPagePubsubs();
        const contentAssets = await loadSpaElementScripts(currentContent);
        const modalAssets = currentModals ? await loadSpaElementScripts(currentModals) : emptySpaAssetResult();
        const pageAssets = await loadSpaPageAssets(doc);

        initPageContent();
        applyTrackerControls();
        runSpaPageInitializers(mergeSpaAssetResults(contentAssets, modalAssets, pageAssets));
        restoreSpaScrollPosition(pushState ? null : historyState, targetURL.hash);
        spaRenderedURL = window.location.href;
        spaRenderedHash = window.location.hash || "";
        collapseMobileNav();
        return true;
    } catch (e) {
        e.zkbContentSwapped = contentSwapped;
        throw e;
    }
}

function getSpaHistoryState(overrides) {
    const currentState = window.history.state || {};
    return Object.assign({}, currentState, {
        zkbSpa: true,
        scrollX: window.scrollX || window.pageXOffset || 0,
        scrollY: window.scrollY || window.pageYOffset || 0
    }, overrides || {});
}

function saveSpaScrollPosition() {
    if (!window.history || !window.history.replaceState) return;
    const currentState = window.history.state;
    if (!currentState || !currentState.zkbSpa) return;
    window.history.replaceState(getSpaHistoryState(), document.title, window.location.href);
}

function scheduleSpaScrollSave() {
    if (spaScrollSaveTimeout) return;
    spaScrollSaveTimeout = setTimeout(function() {
        spaScrollSaveTimeout = null;
        saveSpaScrollPosition();
    }, 150);
}

function scrollToHash(hash) {
    if (!hash) return false;

    try {
        hash = decodeURIComponent(hash.replace(/^#/, ""));
    } catch (e) {
        return false;
    }

    const target = document.getElementById(hash);
    if (!target) return false;
    target.scrollIntoView({ behavior: "auto", block: "start" });
    return true;
}

function restoreSpaScrollPosition(historyState, hash) {
    if (!historyState && scrollToHash(hash)) return;
    const left = historyState ? historyState.scrollX || 0 : 0;
    const top = historyState ? historyState.scrollY || 0 : 0;
    window.scrollTo({ top: top, left: left, behavior: "auto" });
}

function isSpaRenderedURL(href) {
    try {
        const rendered = new URL(spaRenderedURL, window.location.href);
        const current = new URL(href, window.location.href);
        return rendered.pathname === current.pathname && rendered.search === current.search;
    } catch (e) {
        return false;
    }
}

function updateHeadLink(rel, doc) {
    const next = doc.querySelector(`link[rel="${rel}"]`);
    let current = document.querySelector(`link[rel="${rel}"]`);
    if (!next) return;
    if (!current) {
        current = document.createElement("link");
        current.setAttribute("rel", rel);
        document.head.appendChild(current);
    }
    current.setAttribute("href", next.getAttribute("href"));
}

function updateHeadMeta(name, doc) {
    const next = doc.querySelector(`meta[name="${name}"]`);
    let current = document.querySelector(`meta[name="${name}"]`);
    if (!next) return;
    if (!current) {
        current = document.createElement("meta");
        current.setAttribute("name", name);
        document.head.appendChild(current);
    }
    current.setAttribute("content", next.getAttribute("content"));
}

function syncSpaHeadExtras(doc) {
    document.querySelectorAll("[data-spa-head-extra]").forEach(el => el.remove());

    doc.head.querySelectorAll("style").forEach(style => {
        const next = document.createElement("style");
        next.setAttribute("data-spa-head-extra", "style");
        next.textContent = style.textContent;
        document.head.appendChild(next);
    });

    const currentRefresh = document.querySelector('meta[http-equiv="refresh"]');
    if (currentRefresh) currentRefresh.remove();

    const nextRefresh = doc.querySelector('meta[http-equiv="refresh"]');
    if (nextRefresh) {
        const meta = document.createElement("meta");
        copyAttributes(nextRefresh, meta);
        meta.setAttribute("data-spa-head-extra", "refresh");
        document.head.appendChild(meta);
    }
}

function syncPageGlobals(content) {
    if (!content) return;
    window.entityType = content.getAttribute("data-entity-type") || "none";
    window.entityID = content.getAttribute("data-entity-id") || "0";
    window.entityPage = content.getAttribute("data-entity-page") || "";
    window.actualURI = content.getAttribute("data-actual-uri") || window.location.pathname;
}

function clearSpaPageHelpers() {
    if (typeof window.zkbPageCleanup === "function") {
        try {
            window.zkbPageCleanup();
        } catch (e) {
            console.error("SPA page cleanup failed:", e);
        }
    }
    window.zkbPageCleanup = undefined;
    window.prepComments = undefined;
    window.resizeMobileFittingWheel = undefined;
    window.loadRemainingPilots = undefined;
    window.ztopState = undefined;
}

async function loadSpaPageAssets(doc) {
    const assets = doc.querySelector("#zkb-page-scripts");
    const result = emptySpaAssetResult();
    if (!assets) return result;

    for (const link of assets.querySelectorAll('link[rel="stylesheet"]')) {
        await loadSpaStylesheet(link);
    }

    for (const script of assets.querySelectorAll("script")) {
        const loadedScript = await loadSpaScript(script);
        if (loadedScript === "inline") result.inline = true;
        else if (loadedScript && loadedScript.reused) result.reusedScripts.add(loadedScript.key);
        else if (loadedScript && loadedScript.key) result.loadedScripts.add(loadedScript.key);
    }

    return result;
}

async function loadSpaHeadStylesheets(doc) {
    for (const link of doc.head.querySelectorAll('link[rel="stylesheet"]')) {
        await loadSpaStylesheet(link);
    }
}

async function loadSpaElementScripts(root) {
    const result = emptySpaAssetResult();
    if (!root) return result;

    for (const script of Array.from(root.querySelectorAll("script"))) {
        const loadedScript = await loadSpaScript(script);
        if (loadedScript === "inline") result.inline = true;
        else if (loadedScript && loadedScript.reused) result.reusedScripts.add(loadedScript.key);
        else if (loadedScript && loadedScript.key) result.loadedScripts.add(loadedScript.key);
        script.remove();
    }

    return result;
}

function emptySpaAssetResult() {
    return { inline: false, loadedScripts: new Set(), reusedScripts: new Set() };
}

function mergeSpaAssetResults(...results) {
    const merged = emptySpaAssetResult();
    for (const result of results) {
        if (!result) continue;
        merged.inline = merged.inline || result.inline;
        for (const key of result.loadedScripts || []) merged.loadedScripts.add(key);
        for (const key of result.reusedScripts || []) merged.reusedScripts.add(key);
    }
    return merged;
}

function loadSpaStylesheet(link) {
    const href = link.href;
    const key = normalizeAssetURL(href);
    if (!href || spaLoadedStyles.has(key)) return Promise.resolve();

    return new Promise((resolve, reject) => {
        const next = document.createElement("link");
        copyAttributes(link, next);
        next.onload = () => {
            spaLoadedStyles.add(key);
            resolve();
        };
        next.onerror = reject;
        document.head.appendChild(next);
    });
}

function loadSpaScript(script) {
    if (script.src) {
        const key = normalizeAssetURL(script.src);
        if (spaLoadedScripts.has(key)) return Promise.resolve({ key, reused: true });

        return new Promise((resolve, reject) => {
            const next = document.createElement("script");
            copyAttributes(script, next);
            next.defer = false;
            next.async = false;
            next.onload = () => {
                spaLoadedScripts.add(key);
                resolve({ key, reused: false });
            };
            next.onerror = reject;
            document.body.appendChild(next);
        });
    }

    runInlinePageScript(script.textContent || "");
    return Promise.resolve("inline");
}

function copyAttributes(from, to) {
    for (const attr of from.attributes) {
        if (attr.name === "defer") continue;
        to.setAttribute(attr.name, attr.value);
    }
}

function normalizeInlinePageScript(scriptText) {
    const pageGlobals = [
        "killID",
        "pageID",
        "pageType",
        "ranksEpoch",
        "ranksGroup",
        "ranksHasMore",
        "ranksKL",
        "ranksPage",
        "ranksSortDir",
        "ranksSortKey",
        "ranksType",
        "rawBlock",
        "rawToggle",
        "ztopState"
    ].join("|");
    const pageGlobalDeclaration = new RegExp("^\\s*(?:const|let)\\s+(" + pageGlobals + ")\\s*=", "gm");

    return scriptText
        .replace(pageGlobalDeclaration, "window.$1 =")
        .replace(/^(\s*)function\s+(loadRemainingPilots|prepComments|resizeMobileFittingWheel|load_ztop|toNumber|updateDelta|pushSeries|renderSparkline|parseServerLine|sizeToMegabytes|renderServers|renderGroups)\s*\(/gm, "$1window.$2 = function(");
}

function runInlinePageScript(scriptText) {
    const normalizedScript = normalizeInlinePageScript(scriptText || "");
    const spaDocument = new Proxy(document, {
        get(target, prop) {
            if (prop === "addEventListener") {
                return function(type, listener, options) {
                    if (type === "DOMContentLoaded" && typeof listener === "function") {
                        listener.call(target, new Event("DOMContentLoaded"));
                        return;
                    }
                    return target.addEventListener(type, listener, options);
                };
            }

            const value = target[prop];
            return typeof value === "function" ? value.bind(target) : value;
        }
    });

    (new Function("document", normalizedScript))(spaDocument);
}

function normalizeAssetURL(url) {
    try {
        const parsed = new URL(url, window.location.href);
        parsed.search = "";
        parsed.hash = "";
        return parsed.href;
    } catch (e) {
        return url;
    }
}

function runSpaPageInitializers(pageAssets) {
    const reusedScripts = pageAssets && pageAssets.reusedScripts ? pageAssets.reusedScripts : new Set();
    const loadedScripts = pageAssets && pageAssets.loadedScripts ? pageAssets.loadedScripts : new Set();
    if (typeof window.zkbInitOverview === "function" && document.querySelector("#killlist") && hasSpaPageScript(reusedScripts, loadedScripts, "/js/overview.js")) window.zkbInitOverview();
    if (typeof window.zkbInitTypeRanks === "function" && document.querySelector(".rank-table") && hasSpaPageScript(reusedScripts, loadedScripts, "/js/typeranks.js")) window.zkbInitTypeRanks();
    if (typeof window.zkbInitScanalyzer === "function" && document.querySelector("#scaninput") && hasSpaPageScript(reusedScripts, loadedScripts, "/js/scanalyzer.js")) window.zkbInitScanalyzer();
    if (typeof window.zkbInitAsearch === "function" && document.querySelector("#asearchcontent") && hasSpaPageScript(reusedScripts, loadedScripts, "/js/asearch.js")) window.zkbInitAsearch();
    if (typeof window.zkbInitFits === "function" && document.querySelector("#fit-ship-form") && hasSpaPageScript(reusedScripts, loadedScripts, "/js/fits.js")) window.zkbInitFits();
    if (typeof window.zkbInitZtop === "function" && document.querySelector("#ztop-connection") && hasSpaPageScript(reusedScripts, loadedScripts, "/js/ztop.js")) window.zkbInitZtop();
    if (typeof window.zkbInitMarket === "function" && document.querySelector("#market") && hasSpaPageScript(reusedScripts, loadedScripts, "/js/market.js")) window.zkbInitMarket();
    if (typeof window.zkbInitSovereigntyMap === "function" && document.querySelector(".sovereignty-map-component") && hasSpaPageScript(reusedScripts, loadedScripts, "/js/sovereignty-map.js")) window.zkbInitSovereigntyMap();
    if (typeof window.resizeMobileFittingWheel === "function") window.resizeMobileFittingWheel();
}

function hasSpaPageScript(reusedScripts, loadedScripts, pathname) {
    return hasReusedSpaScript(reusedScripts, pathname) || hasReusedSpaScript(loadedScripts, pathname);
}

function hasReusedSpaScript(reusedScripts, pathname) {
    for (const scriptURL of reusedScripts) {
        try {
            if (new URL(scriptURL).pathname === pathname) return true;
        } catch (e) {
            if (scriptURL.includes(pathname)) return true;
        }
    }
    return false;
}

function collapseMobileNav() {
    const nav = document.getElementById("navbar-main");
    if (!nav || !window.bootstrap) return;
    const collapse = bootstrap.Collapse.getInstance(nav);
    if (collapse) collapse.hide();
}

function fullNavigate(href) {
    hideTransientTooltips();
    window.location.href = href;
}

function navigateTo(href) {
    let url;
    try {
        url = new URL(href, window.location.href);
    } catch (e) {
        return fullNavigate(href);
    }

    if (url.origin !== window.location.origin || isSpaExcludedPath(url.pathname) || !url.pathname.endsWith("/")) {
        return fullNavigate(url.href);
    }

    return spaNavigate(url.href, true);
}

function postKillmailSubmit(event) {
    const form = this;
    if ((form.getAttribute("method") || "get").toLowerCase() !== "post") return;
    if (!window.history || !window.history.pushState || !window.fetch || !window.FormData || !window.DOMParser) return;

    event.preventDefault();
    submitPostKillmailForm(form);
}

async function submitPostKillmailForm(form) {
    if (form.getAttribute("data-zkb-submitting") === "1") return;
    form.setAttribute("data-zkb-submitting", "1");

    const targetURL = new URL(form.getAttribute("action") || form.action || "/post/", window.location.href);
    saveSpaScrollPosition();
    hideTransientTooltips();
    spaNavigationGeneration++;
    clearPendingLittleKillLoads();
    clearPendingDailyAsyncLoads();

    if (spaAbortController) spaAbortController.abort();
    spaAbortController = new AbortController();

    try {
        const response = await fetch(targetURL.href, {
            method: "POST",
            credentials: "same-origin",
            body: new FormData(form),
            headers: {
                "X-Requested-With": "XMLHttpRequest"
            },
            signal: spaAbortController.signal
        });

        if (!response.ok) return submitFormNormally(form);

        const html = await response.text();
        const responseURL = new URL(response.url || targetURL.href, window.location.href);
        const doc = new DOMParser().parseFromString(html, "text/html");
        if (!await renderSpaDocument(doc, responseURL, true, null)) return submitFormNormally(form);
    } catch (e) {
        if (e.name === "AbortError") return;
        console.error("Killmail post failed:", e);
        if (!e.zkbContentSwapped) submitFormNormally(form);
    } finally {
        form.removeAttribute("data-zkb-submitting");
    }
}

function submitFormNormally(form) {
    hideTransientTooltips();
    HTMLFormElement.prototype.submit.call(form);
}

function prepTippy() {
	clearTimeout(prepTippyTimeout);
	document.querySelectorAll('[rel="tooltip"], [title]:not([title=""]), [data-highlight-explanation]')
		.forEach(el => {
			// Skip empty titles or tooltips
			const content =
				el.getAttribute('data-highlight-explanation') ||
				el.getAttribute('tooltip') ||
				el.getAttribute('title');

			if (!content || content.trim() === '') return;

			// Prevent double-initialization
			if (el._tippy) return;

			// Remove native tooltip
			el.setAttribute('prev-title', content);
			el.removeAttribute('title');

			tippy(el, {
				content,
				allowHTML: true,
				trigger: el.hasAttribute('data-highlight-explanation') ? 'click' : 'mouseenter focus',
				delay: el.hasAttribute('data-highlight-explanation') ? 0 : 250,
				onMount() {
					if (el.hasAttribute('data-highlight-explanation')) doFormats();
				},
				onShow(instance) {
					if (tippy.hideAll) tippy.hideAll({ exclude: instance });
				},
			});
		});
	prepTippyTimeout = setTimeout(prepTippy, 500);
}

function hideTransientTooltips(event) {
    if (event?.type === 'pointerdown' && event.target.closest?.('[data-highlight-explanation]')) return;
    if (window.tippy && window.tippy.hideAll) window.tippy.hideAll({ duration: 0 });
    const legacyTooltip = document.getElementById("ttooltip");
    if (legacyTooltip) legacyTooltip.classList.add("d-none");
}

function closeLegacyTooltipClick(event) {
    event.preventDefault();
    hideTransientTooltips();
}

function destroyTooltipsIn(root) {
    if (!root) return;
    if (root._tippy) root._tippy.destroy();
    root.querySelectorAll("[data-tippy-root], [rel='tooltip'], [prev-title]").forEach(el => {
        if (el._tippy) el._tippy.destroy();
    });
}

function copyToClipboard(e) {
    if (this.closest && this.closest(".noclipboard")) return;
    console.log(this);
    const raw = getRawValue($(this));
    console.log(raw);
    if (navigator.clipboard.writeText) {
        navigator.clipboard.writeText(raw);
        showToast(raw + ' has been copied to your clipboard');
    }
}

function copyLinkClick(event) {
    event.preventDefault();
    const href = this.getAttribute("href") || this.getAttribute("data-zkb-copy-link") || window.location.href;
    const link = new URL(href, window.location.origin).href;
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(link).then(function () {
            showToast("Campaign link copied to your clipboard");
        }).catch(function () {
            showToast("Unable to copy campaign link", 5000);
        });
    }
}

const asciiForwardSlash = '/'.charCodeAt(0);
const asciiBackSlash = '\\'.charCodeAt(0);

function checkForSearchKey(event) {
    if (!keyboardShortcutsEnabled()) return;
    if ($("input:focus, textarea:focus").length == 0) {
        if (event.which == asciiForwardSlash || event.which == '^'.charCodeAt(0)) {$("#searchbox").focus(); return false; }
        if (event.which == asciiBackSlash) {
            navigateTo('/asearch/');
            return false;
        }
    }
}

function keyboardShortcutsEnabled() {
    return localStorage.getItem('zkb-keyboard-shortcuts') !== 'off';
}

function keyboardShortcutsEnabledChange() {
    localStorage.setItem('zkb-keyboard-shortcuts', this.checked ? 'on' : 'off');
}

function compactViewChange() {
    localStorage.setItem('zkb-compact', this.checked ? 'on' : 'off');
    document.documentElement.classList.toggle('zkb-compact', this.checked);
}

function keyboardTargetIsEditable(target) {
    return !!target.closest?.('input, textarea, select, [contenteditable]:not([contenteditable="false"])');
}

function openKeyboardShortcuts() {
    document.getElementById('keyboardShortcutsEnabled').checked = keyboardShortcutsEnabled();
    const scopes = {
        list: !!document.querySelector('[data-kill-id], .killListRow[killID]'),
        detail: window.location.pathname.startsWith('/kill/'),
        asearch: !!document.getElementById('asearchcontent'),
        market: !!document.getElementById('market')
    };
    document.querySelectorAll('#keyboardShortcutsModal [data-shortcut-scope]').forEach(function(section) {
        section.classList.toggle('d-none', !scopes[section.getAttribute('data-shortcut-scope')]);
    });
    showModal('#keyboardShortcutsModal');
}

function selectKillRow(direction) {
    const rows = Array.from(document.querySelectorAll('.killListRow[data-kill-id], .killListRow[killID], .tr-killmail[data-kill-id], .tr-killmail[killID]'));
    if (!rows.length) return false;
    let index = rows.findIndex(function(row) { return String(row.getAttribute('data-kill-id') || row.getAttribute('killID')) === String(keyboardSelectedKillID); });
    index = direction > 0 ? Math.min(index + 1, rows.length - 1) : (index < 0 ? rows.length - 1 : Math.max(index - 1, 0));
    rows.forEach(function(row) { row.classList.remove('zkb-keyboard-selected'); row.removeAttribute('aria-current'); });
    const row = rows[index];
    keyboardSelectedKillID = row.getAttribute('data-kill-id') || row.getAttribute('killID');
    row.classList.add('zkb-keyboard-selected');
    row.setAttribute('aria-current', 'true');
    row.scrollIntoView({ block: 'nearest' });
    return true;
}

function selectedKillRow() {
    return document.querySelector('.zkb-keyboard-selected[data-kill-id], .zkb-keyboard-selected[killID]');
}

function selectedKillUrl() {
    const row = selectedKillRow();
    if (!row) return null;
    return '/kill/' + (row.getAttribute('data-kill-id') || row.getAttribute('killID')) + '/';
}

function navigateResultsPage(direction) {
    const activeAsearchPage = document.querySelector('#asearchcontent .pagenum.btn-primary');
    if (activeAsearchPage) {
        const pages = Array.from(document.querySelectorAll('#asearchcontent .pagenum'));
        const page = pages[pages.indexOf(activeAsearchPage) + direction];
        if (page) { page.click(); return true; }
    }
    const link = document.querySelector(direction > 0 ? 'a[rel~="next"]' : 'a[rel~="prev"], a[rel~="previous"]');
    if (!link) return false;
    link.click();
    return true;
}

function copyShortcutLink(url) {
    if (!navigator.clipboard || !navigator.clipboard.writeText) return;
    navigator.clipboard.writeText(new URL(url, window.location.origin).href).then(function() {
        showToast('Link copied to your clipboard');
    }).catch(function() { showToast('Unable to copy link', 5000); });
}

function handleKeyboardShortcut(event) {
    if (event.defaultPrevented || event.isComposing) return;

    const key = event.key.toLowerCase();
    const editable = keyboardTargetIsEditable(event.target);
    const modal = document.querySelector('.modal.show');

    if (modal) {
        if (key === 'escape') bootstrap.Modal.getInstance(modal)?.hide();
        return;
    }
    if (!keyboardShortcutsEnabled() && key !== '?') return;

    if (key === '?' && !editable && !event.ctrlKey && !event.metaKey && !event.altKey) {
        event.preventDefault();
        openKeyboardShortcuts();
        return;
    }
    if (key === 'escape') {
        const marketSearch = document.getElementById('market-search');
        if (document.activeElement === marketSearch && marketSearch.value) {
            event.preventDefault();
            marketSearch.value = '';
            marketSearch.dispatchEvent(new Event('input'));
            return;
        }
        keyboardGoPending = false;
        clearTimeout(keyboardGoTimer);
        hideToast(keyboardGoToast);
        keyboardGoToast = null;
        document.activeElement?.blur();
        document.querySelectorAll('.dropdown-menu.show').forEach(function(menu) { bootstrap.Dropdown.getInstance(menu.previousElementSibling)?.hide(); });
        return;
    }
    if (editable) {
        if (event.target.id === 'market-search') {
            if ((key === 'arrowdown' || key === 'arrowup') && window.zkbMarketMoveSelection?.(key === 'arrowdown' ? 1 : -1)) {
                event.preventDefault();
                return;
            }
            if (key === 'enter' && window.zkbMarketOpenSelection?.()) {
                event.preventDefault();
                return;
            }
        }
        if (document.getElementById('asearchcontent') && key === 'enter' && (event.ctrlKey || event.metaKey)) {
            event.preventDefault();
            if (typeof doQuery === 'function') doQuery();
        }
        return;
    }
    if (event.ctrlKey || event.metaKey || event.altKey) {
        if (key === 'v' && (event.ctrlKey || event.metaKey) && !event.altKey) {
            event.preventDefault();
            pasteCrestUrl();
            return;
        }
        if (!document.getElementById('asearchcontent') || !event.altKey || event.ctrlKey || event.metaKey) return;
        const target = { r: 'a.btn-secondary[href="/asearch/"]', s: '#btn_save', e: '#btn_export', f: '#asearch-autocomplete' }[key];
        const control = target && document.querySelector('#asearchcontent ' + target);
        if (!control) return;
        event.preventDefault();
        if (key === 'r' && !confirm('Reset all Advanced Search filters?')) return;
        key === 'f' ? control.focus() : control.click();
        return;
    }

    if (keyboardGoPending) {
        keyboardGoPending = false;
        clearTimeout(keyboardGoTimer);
        const profileLink = { c: '#nav-character-link', o: '#nav-corporation-link', l: '#nav-alliance-link' }[key];
        const destination = profileLink ? document.querySelector(profileLink)?.getAttribute('href') : { h: '/', a: '/asearch/', e: '/market/44992/', f: '/fits/', s: 'https://eveship.fit/', w: '/wars/', r: '/character/ranks/k/all/alltime/1/', m: '/map/index.html' }[key];
        if (profileLink && (!destination || destination.endsWith('/0/'))) {
            event.preventDefault();
            hideToast(keyboardGoToast);
            keyboardGoToast = null;
            showToast('Please log in to use that shortcut.', 5000);
            return;
        }
        if (key === 'p') {
            event.preventDefault();
            hideToast(keyboardGoToast);
            keyboardGoToast = null;
            pasteCrestUrl();
            return;
        }
        if (!destination) return;
        event.preventDefault();
        hideToast(keyboardGoToast);
        keyboardGoToast = null;
        if (key === 'm' || key === 's') window.open(destination, '_blank', 'noopener');
        else navigateTo(destination);
        return;
    }
    if (key === 'g') {
        keyboardGoPending = true;
        clearTimeout(keyboardGoTimer);
        keyboardGoTimer = setTimeout(function() { keyboardGoPending = false; }, 4000);
        keyboardGoToast = showToast('Go to: H home, C character, O corporation, L alliance, A search, E EVEconomy, F fits, S simulator, W wars, R ranks, M map, P post clipboard killmail', 4000);
        return;
    }

    if (document.getElementById('market')) {
        if (key === 'f') { event.preventDefault(); document.getElementById('market-search')?.focus(); return; }
        if (key === 'l') { event.preventDefault(); document.getElementById('market-scroll-lock')?.click(); return; }
    }

    if (key === 'j' || key === 'k') {
        if (selectKillRow(key === 'j' ? 1 : -1)) event.preventDefault();
        return;
    }
    if ((key === 'home' || key === 'end') && selectedKillRow()) {
        keyboardSelectedKillID = null;
        if (selectKillRow(key === 'home' ? 1 : -1)) event.preventDefault();
        return;
    }
    if (key === 'n' || key === 'p') {
        if (navigateResultsPage(key === 'n' ? 1 : -1)) event.preventDefault();
        return;
    }
    const selectedUrl = selectedKillUrl();
    if (selectedUrl) {
        if (key === 'enter') { event.preventDefault(); navigateTo(selectedUrl); return; }
        if (key === 'o') { event.preventDefault(); window.open(selectedUrl, '_blank', 'noopener'); return; }
        if (key === 'c') { event.preventDefault(); copyShortcutLink(selectedUrl); return; }
        if (key === 'f') {
            const star = selectedKillRow().querySelector('[data-zkb-favorite-kill]');
            event.preventDefault();
            if (characterID <= 0) { showToast('Please log in to favorite killmails.', 5000); return; }
            if (star) star.click();
            else if (typeof doFavorite === 'function') doFavorite(parseInt(keyboardSelectedKillID, 10));
            return;
        }
    }

    if (window.location.pathname.startsWith('/kill/')) {
        const detailActions = {
            arrowleft: '#killmail-previous',
            arrowright: '#killmail-next',
            f: '[data-zkb-favorite-kill]:not([data-zkb-favorite-scope])',
            e: '#killmail-export',
            s: '[data-zkb-save-fitting]',
            b: '#detail-navibar a[href^="/related/"]',
            x: '.related-killmail a[href^="/kill/"]'
        };
        if (key === 'c') { event.preventDefault(); copyShortcutLink(window.location.href); return; }
        if (key === 'f' && characterID <= 0) { event.preventDefault(); showToast('Please log in to favorite killmails.', 5000); return; }
        const control = document.querySelector(detailActions[key]);
        if (control) { event.preventDefault(); control.click(); return; }
    }

    if (key === 'r') { event.preventDefault(); spaNavigate(window.location.href, false); }
}

function startWebSocket() {
	try {
		if (ws) return;
		if (location.pathname != '/ztop/' && characterID == 0) return;

        addCurrentPagePubsubs();
        ws = new ReconnectingWebSocket((window.location.hostname == 'localhost' ? 'ws' : 'wss' ) + '://' + window.location.hostname + '/websocket/', '', {maxReconnectAttempts: 15});
        ws.onmessage = function(event) {
                wslog(event.data);
        };
        ws.onopen = function(event) {
            doSubs();
        };

        console.log('WebSocket connected');
    } catch (e) {
		console.error('WebSocket failed to start:', e);
    }
}

const basePubsubs = ['public'];
let pubsubs = basePubsubs.slice();
let pubsubGeneration = 0;

function getCurrentPagePubsubs() {
    const channels = [];

    if (entityType != 'none') {
        var channel = entityType + ":" + entityID;
        if (entityPage != 'index' && entityPage != 'overview') channel = channel + ":" + entityPage;
        channels.push(channel);
        channels.push('stats:' + channel);
    }

    if (window.location.pathname == '/') channels.push('all:*');
    if (window.location.pathname == '/ztop/') channels.push('ztop');

    return channels;
}

function addPubsubChannel(channel) {
    if (channel && !pubsubs.includes(channel)) pubsubs.push(channel);
}

function addCurrentPagePubsubs() {
    getCurrentPagePubsubs().forEach(addPubsubChannel);
}

function syncPagePubsubs() {
    const previousPubsubs = pubsubs.slice();
    pubsubGeneration++;
    pubsubs = previousPubsubs.filter(isPersistentPubsub);
    basePubsubs.forEach(addPubsubChannel);
    addCurrentPagePubsubs();

    if (!ws) {
        if (window.location.pathname == '/ztop/') startWebSocket();
        return;
    }
    if (window.location.pathname != '/ztop/' && characterID == 0) {
        ws.close();
        ws = undefined;
        return;
    }

    previousPubsubs
        .filter((channel) => !isPersistentPubsub(channel) && !pubsubs.includes(channel))
        .forEach((channel) => unpubsub(channel));

    pubsubs
        .filter((channel) => !previousPubsubs.includes(channel))
        .forEach((channel) => pubsub(channel, true));
}

function doSubs() {
    pubsubs.forEach((e) => { pubsub(e, true); });
}

function isPersistentPubsub(channel) {
    return basePubsubs.includes(channel) || channel.startsWith('tracker:');
}

function htmlNotify (data) 
{
    if (tn === false) return;
    if("Notification" in window) {
        if (Notification.permission !== 'denied' && Notification.permission !== "granted") {
            Notification.requestPermission(function (permission) {
                if (permission === 'granted') htmlNotify(data);
            });
            return;
        }
        if (Notification.permission === 'granted') {
            var notif = new Notification(data.title, {
                body: data.iskStr,
                icon: data.image,
                tag: data.url
            });
            setTimeout(function() { notif.close() }, 20000);
            notif.onclick = function () {
                notif.close();
                window.open(data.url).focus();
            };
        }
    }
}

function wslog(msg)
{
    if (msg === 'ping' || msg === 'pong') return;
    json = JSON.parse(msg);
    if (json.action === 'tqStatus') {
        setLiveCounter($('#lasthour'), json.kills);
        updateTqStatus(json.tqStatus, json.tqCount);
    } else if (json.action === 'reload') {
        console.log('Reload imminent in the next 5 minutes');
        setTimeout("location.reload(true);", Math.floor(1 + (Math.random() * 500000)));
    } else if (json.action === 'bigkill') {
        htmlNotify(json);
    } else if (json.action === 'sponsored') {
        updateSponsoredKillmail(json);
    } else if (json.action === 'lastHour') {
        setLiveCounter($('#lasthour'), json.kills);
    } else if (json.action === 'audio') {
        audio(json.uri);
    } else if (json.action === 'comment') {
        $("#commentblock").html(json.html);
    } else if (json.action === 'littlekill') {
        queueLittleKill(json.killID);
    } else if (json.action == 'statsbox') {
        console.log(json);
        statsboxUpdate(json);
    } else if (json.action == 'message') {
        console.log(json);
        if (json.message.length > 0) $("#zkb-message").html(json.message).addClass('text-center').removeClass('d-none');
        else $("#zkb-message").html('').removeClass('text-center').addClass('d-none');
    } else if (json.action == 'ztop') {
        if (json.payload && typeof window.ztopUpdate === 'function') {
            window.ztopUpdate(json.payload);
        }
    } else {
        console.log("Unknown action: " + json.action);
    }
}

function updateSponsoredKillmail(json) {
    const sponsored = $("#sponsored-isk");
    if (sponsored.length == 0) return;

    const isk = Number(json.isk || 0);
    sponsored.attr("raw", isk).attr("format", "format-isk-once").text(isk);
    $("#sponsored-isk-row").toggleClass("d-none", isk <= 0);
    doFormats();
    if (isk > 0) showToast("This killmail has new sponsorship.", 5000);
}

function setLiveCounter(elem, value) {
    const parsed = Number(value);
    if (Number.isFinite(parsed)) elem.attr('raw', parsed);
    else elem.attr('raw', value == null ? '' : String(value));
    const formatted = Number.isFinite(parsed) ? parsed.toLocaleString() : String(value || '');
    doFieldUpdate(elem, formatted);
}

function queueLittleKill(killID) {
    if (!killID || pendingLittleKills.includes(killID)) return;
    if (pendingLittleKills.length >= 50) pendingLittleKills.shift();
    pendingLittleKills.push(killID);
    loadLittleMail();
}

function loadLittleMail() {
    if (pendingLittleKillTimeout || pendingLittleKillRequest || pendingLittleKills.length == 0) return;
    const generation = spaNavigationGeneration;
    pendingLittleKillTimeout = setTimeout(function() {
        pendingLittleKillTimeout = null;
        if (generation !== spaNavigationGeneration) return;
        const killID = pendingLittleKills.shift();
        pendingLittleKillRequest = $.get("/cache/24hour/killlistrow/" + killID + "/")
            .done(function(data) {
                if (generation === spaNavigationGeneration) addLittleKill(data);
            })
            .always(function() {
                pendingLittleKillRequest = null;
                if (generation === spaNavigationGeneration) loadLittleMail();
            });
    }, Math.floor(Math.random() * 1000));
}

function loadKillRow(killID, rowUrl = "", retries = 0) {
        fetch(rowUrl || "/cache/24hour/killlistrow/" + killID + "/", { credentials: 'same-origin' })
            .then(function(res) {
                if (!res.ok) throw new Error('Failed to load kill row');
                return res.text();
            })
            .then(function(data) {
                addKillRow(data, killID);
            })
            .catch(function() {
                retries++;
                if (retries < 3) setTimeout(loadKillRow.bind(null, killID, rowUrl, retries), 1000);
            });
}

function addKillRow(data, id) {
    const row = document.getElementById('kill-' + id);
    if (row) row.outerHTML = data;
    doFormats();
    assignRowColor();
    adjustKillmailPresentation();
}

var dateFormatter = new Intl.DateTimeFormat(undefined, {dateStyle: 'long', timeZone: 'UTC' });
var longFormatter = new Intl.DateTimeFormat(undefined, {dateStyle: 'long', timeStyle: 'long', timeZone: 'UTC' });
function adjustKillmailPresentation() {
    const killmailsBody = document.getElementById('killmailstobdy');
    if (!killmailsBody) return;

    // Remove excess killmails
    while (killmailsBody.getAttribute('data-no-row-prune') !== '1' && document.querySelectorAll('.tr-killmail').length > 50) {
        const rows = document.querySelectorAll('.tr-killmail');
        const lastRow = rows[rows.length - 1];
        if (!lastRow) break;
        lastRow.remove();
    }

    // Ensure the last row isn't a dangling date row
    while (killmailsBody.lastElementChild && killmailsBody.lastElementChild.classList.contains('tr-date')) {
        killmailsBody.lastElementChild.remove();
    }

    // Keep only the first date marker per day. Hiding duplicates breaks table striping
    // because nth-of-type still counts hidden rows.
    let priorDate = undefined;
    document.querySelectorAll('.tr-date').forEach(function(row) {
        const date = row.getAttribute('data-kill-date') || row.getAttribute('date');
        if (date == priorDate) {
            row.remove();
            return;
        }
        priorDate = date;
    });
}

function prepKills(data) {
    const tbody = document.getElementById('killmailstobdy');
    if (!tbody || !Array.isArray(data)) return;

    for (let i = 0; i < data.length; i++) {
        const killID = data[i];
        const tr = document.createElement('tr');
        tr.id = 'kill-' + killID;
        tr.className = 'fetchme';
        tr.setAttribute('data-kill-id', killID);
        const td = document.createElement('td');
        td.className = 'visually-hidden';
        td.colSpan = 7;
        td.textContent = 'Loading killmail';
        tr.appendChild(td);
        tbody.appendChild(tr);
        loadKillRow(killID);
    }

    const loading = document.getElementById('kms_loading');
    if (loading) loading.remove();
}

var killdata = undefined;
var killdata = undefined;
function addLittleKill(data) {
	const y = window.scrollY;

    var data = $(data);
    killdata = $(data);
    $("#killlist tbody tr").first().before(data);
    doFormats();

	// Keep the page from growing too much...
	while ($("#killlist tbody tr").length > 100) $("#killlist tbody tr:last").remove();
	// Tell the user what's going on and not to expect sequential killmails
	if ($("#livefeednotif").length == 0) {
		$("#killlist thead tr").after($(document.createElement('tr')).append(
			$(document.createElement('td')).attr({id: 'livefeednotif', colspan: 7}).append(
				$(document.createElement('strong')).append($(document.createElement('em')).text('Live feed - killmails may be out of order.')))));
	}
	assignRowColor();
	adjustKillmailPresentation();

	// lets prevent the page from jumping around
	window.scrollTo(0, y);
}

/* This is currently not used, it is here as a proof of concept */
function addLittleKillInOrder(data) {
    let added = false;
    let lastrow = undefined;
    let rows = [].reverse.call($("#killmailstobdy tr"));
    data = $(data);
    data.hide();
    let killid = Number(data.attr('data-kill-id') || data.attr('killid'));
    console.log('loading', killid);
    for (row of rows) {
        row = $(row);
        let curKillID = Number(row.attr('data-kill-id') || row.attr('killid'));
        if (isNaN(curKillID)) continue;
        if (curKillID == killid) return; // we're already displaying this killmail
        if (curKillID > killid) {  row.after(data); break; }
        lastrow = row;
    }
    lastrow.before(data);
    setTimeout(() => { data.show('slow');}, 1);

    while ($("#killmailstobdy tr").length > 50) $("#killmailstobdy tr").last().remove()
}
function audio(uri)
{
    var audio = new Audio(uri);
    audio.volume = 0.1;
    audio.play();
}

function saveFitting(id) {
    $('#modalMessageBody').empty().append($(document.createElement('div')).addClass('text-white').text('Saving fit....'));
    showModal('#modalMessage');

    var request = $.ajax({
url: "/ccpsavefit/" + id + "/",
type: "GET",
dataType: "text"
});

request.done(function(msg) {
        $('#modalMessageBody').empty().append($(document.createElement('div')).addClass('text-white').text(msg));
        showModal('#modalMessage');
        });
request.fail(function() {
    $('#modalMessageBody').text('Unable to save the fit. Please try again.');
});

}


let sortOrder = 1;
let sortColumn = 0;
function sortItemTableClick(event) {
    event.preventDefault();
    const column = parseInt(this.getAttribute("data-zkb-sort-column"), 10);
    if (Number.isNaN(column)) return;
    doSort(column, this.getAttribute("data-zkb-sort-hide") === "true");
}

function doSort(column, doHide)
{
    if (doHide) $(".hide-when-sorted").hide();
    else $(".hide-when-sorted").show();

    let order;
    if (column != sortColumn) {
        if (column >= 2) order = -1;
        else order = 1;
    }
    else order = -1 * sortOrder;
    if (column == 0) order = 1;

    //if (column == sortColumn && order == sortOrder) return;

    sortItemTable(column, order);
    sortColumn = column;
    sortOrder = order;
}

function sortItemTable(column, order) {
    const table = document.getElementById("itemTable");
    if (!table || !table.tBodies.length) return;

    const tbody = table.tBodies[0];
    const numericSort = column != 1;
    const rows = Array.from(tbody.rows).map(function(row, index) {
        const cell = row.cells[column];
        let value = cell ? cell.getAttribute('data-order') : null;
        value = (value == null && cell) ? cell.textContent.trim() : value;
        if (value == null) value = '';

        if (numericSort) {
            value = parseFloat(value);
            if (isNaN(value)) value = 0;
        }

        return { row: row, value: value, index: index };
    });

    rows.sort(function(a, b) {
        if (a.value === b.value) return a.index - b.index;
        return (a.value > b.value ? 1 : -1) * order;
    });

    const fragment = document.createDocumentFragment();
    rows.forEach(function(entry) {
        fragment.appendChild(entry.row);
    });
    tbody.appendChild(fragment);
} 

function parseKillmailUrl(str) {
    const match = (str || '').trim().match(/\/killmails\/(\d+)\/([a-f0-9]{40})\/?/i);
    if (!match) return null;

    return {
        killID: parseInt(match[1], 10),
        hash: match[2]
    };
}

function sendCrestUrl() {
    const parsed = parseKillmailUrl($("#killmailurl").val());
    if (!parsed || parsed.killID <= 0) return;

    const url = ['/crestmail/', parsed.killID, '/', parsed.hash, '/'].join('');
    $.get(url);
}

function submitKillmailUrl(str) {
    if (!parseKillmailUrl(str)) return false;

    $('#externalurl').val(str);
    const form = document.getElementById('externalkmform');
    if (!form) return false;
    submitPostKillmailForm(form);
    return true;
}

function submitSearchboxKillmail() {
    const searchbox = $('#searchbox');
    if (!submitKillmailUrl(searchbox.val())) return false;
    searchbox.val('').blur();
    return true;
}

function pasteCrestUrl() {
    setTimeout(pasteCrestUrlAsync, 1);
    return false;
}
async function pasteCrestUrlAsync() {
    try {
        const isFirefox = navigator.userAgent.toLowerCase().includes('firefox');
        if (isFirefox) return navigateTo('/post/');

        let str = await navigator.clipboard.readText();
        if (!submitKillmailUrl(str)) return navigateTo('/post/');
        console.log('submitted');

        return false;
    } catch (e) {
        console.log(e);
        return navigateTo('/post/');
    }
}

function addKillListClicks()
{
    $(".killListRow").off('click.zkb-killrow').on('click.zkb-killrow', function(event) {
            if (event.which === 2) return false;
            const killID = $(this).attr('data-kill-id') || $(this).attr('killID');
            console.log(killID);
            navigateTo('/kill/' + killID + '/');
            return false;
            });
}

function doSponsor(url)
{
    $('#modalMessageBody').load(url);
    $('#modalTitle').text('Sponsor this killmail');
    showModal('#modalMessage');
}

function sponsorClick(event) {
    event.preventDefault();
    const url = this.getAttribute("data-zkb-sponsor-url");
    if (url) doSponsor(url);
}

function saveFittingClick(event) {
    event.preventDefault();
    const id = parseInt(this.getAttribute("data-zkb-save-fitting"), 10);
    if (!Number.isNaN(id)) saveFitting(id);
}

function selectOnClick() {
    if (typeof this.select === "function") this.select();
}

function copyFittingExportClick() {
    if (typeof this.select === "function") this.select();
    const status = document.getElementById(this.getAttribute("aria-describedby"));
    const label = this.getAttribute("data-zkb-copy-fitting-export") || "Fitting";
    if (!navigator.clipboard || !navigator.clipboard.writeText) {
        if (status) status.textContent = "Clipboard access is unavailable. Select and copy the text manually.";
        return;
    }
    navigator.clipboard.writeText(this.value).then(function () {
        if (status) status.textContent = label + " copied to your clipboard.";
        showToast(label + " copied to your clipboard");
    }).catch(function () {
        if (status) status.textContent = "Unable to copy automatically. Select and copy the text manually.";
    });
}

function historyBackClick(event) {
    event.preventDefault();
    history.go(-1);
}

function ingameLinkClick(event) {
    event.preventDefault();
    const src = this.getAttribute("data-zkb-ingame-link-src");
    const target = document.getElementById("ingamelinkcontent");
    if (src && target) {
        target.textContent = "";
        const iframe = document.createElement("iframe");
        iframe.src = src;
        iframe.width = "100%";
        iframe.setAttribute("rows", "3");
        iframe.title = "In Game Link";
        target.appendChild(iframe);
    }
    showModal("#ingamelink");
}

function showGroupingClick(event) {
    event.preventDefault();
    const type = this.getAttribute("data-zkb-show-grouping");
    if (!type) return;
    $(".grouping-" + type).show();
    $(".grouping-all-" + type).hide();
}

function loadRemainingPilotsTrigger() {
    if (typeof window.loadRemainingPilots === "function") window.loadRemainingPilots();
}

function sponsorSliderClick(event) {
    event.preventDefault();
    const baseUrl = this.getAttribute("data-zkb-sponsor-slider");
    if (!baseUrl) return;
    const amount = $("#slider").attr("value") || $("#slider").val() || "0";
    doSponsor(baseUrl + amount + "/");
}

function loginRequiredClick(event) {
    event.preventDefault();
    alert(this.getAttribute("data-zkb-login-required") || "Please log in first.");
}

function commentUpVoteClick(event) {
    event.preventDefault();
    const pageID = this.getAttribute("data-zkb-comment-page");
    const commentID = this.getAttribute("data-zkb-comment-upvote");
    if (pageID && commentID) commentUpVote(pageID, commentID);
}

function relatedKillRowClick(event) {
    if (event.which !== 1) return;
    const target = event.target;
    if (target && target.closest && target.closest("a, button, input, textarea, select")) return;

    const killID = parseInt(this.getAttribute("data-zkb-related-kill"), 10);
    if (Number.isNaN(killID) || killID <= 0) return;

    event.preventDefault();
    navigateTo("/kill/" + killID + "/");
    return false;
}

function confirmSubmit(event) {
    const message = this.getAttribute("data-zkb-confirm");
    if (message && !confirm(message)) {
        event.preventDefault();
        return false;
    }
}

function favoriteKillClick(event) {
    event.preventDefault();
    const killID = parseInt(this.getAttribute("data-zkb-favorite-kill"), 10);
    if (Number.isNaN(killID)) return;
    doFavorite(killID, this, this.getAttribute("data-zkb-favorite-scope") || undefined);
}

function statRangeClick(event) {
    event.preventDefault();
    const targetRange = this.getAttribute("data-zkb-stat-range");
    if (!targetRange) return;

    $(".alltime-ranks, .recent-ranks, .weekly-ranks").addClass("d-none");
    $("." + targetRange).removeClass("d-none");
    $(".stat-range").removeClass("btn-primary stat-active").addClass("btn-secondary");
    $(this).removeClass("btn-secondary").addClass("btn-primary stat-active");
}

function doFavorite(killID, star, scope) {
    scope = scope || "character";
    var favoriteStars = favoriteStarsForScope(killID, scope);
    var clickedElement = star ? $(star) : favoriteStars.first();
    var clickedStar = clickedElement.hasClass("fa-star") ? clickedElement : clickedElement.find(".fa-star").first();
    var action = clickedStar.length ? (clickedStar.hasClass("fas") ? "remove" : "save") : (getFavoritesByScope()[scope].has(killID) ? "remove" : "save");
    var url = scope === "character" ? '/account/favorite/' + killID + '/' + action + '/' : '/account/favorite/' + scope + '/' + killID + '/' + action + '/';
    $.post(url, function( result ) {
		console.log(result);
        var isFavorite = (result.favorited !== undefined) ? result.favorited : result.color === "#FDBC2C";
        applyFavoriteStarState(favoriteStars, scope, isFavorite);
        updateFavoriteState(killID, isFavorite, scope);
		showToast(result.message, 5000);
    }, "json").fail(function() {
        showToast("Unable to update favorite. Please try again.", 5000);
    });
}

function applyFavoriteStars() {
    const favoritesByScope = getFavoritesByScope();
    applyFavoriteControls();

    $('[class*="fav-star-"]').each(function() {
        const star = $(this);
        const favoriteInfo = getFavoriteStarInfo(this);
        if (!favoriteInfo) return;

        const isFavorite = favoritesByScope[favoriteInfo.scope].has(favoriteInfo.killID);
        applyFavoriteStarState(star, favoriteInfo.scope, isFavorite);
    });
}

function applyFavoriteControls() {
    const permissions = window.zkbFavoritePermissions || {};
    $(".favorite-corporation").toggleClass("d-none", !permissions.corporation);
    $(".favorite-alliance").toggleClass("d-none", !permissions.alliance);
}

function updateFavoriteState(killID, isFavorite, scope) {
    scope = scope || "character";
    const favoritesByScope = window.zkbFavoritesByScope || { character: window.zkbFavorites || [], corporation: [], alliance: [] };
    const favoriteSet = new Set((favoritesByScope[scope] || []).map(Number));
    killID = Number(killID);

    if (isFavorite) favoriteSet.add(killID);
    else favoriteSet.delete(killID);

    favoritesByScope[scope] = Array.from(favoriteSet);
    window.zkbFavoritesByScope = favoritesByScope;
    if (scope === "character") window.zkbFavorites = favoritesByScope.character;
}

function getFavoritesByScope() {
    const favoritesByScope = window.zkbFavoritesByScope || { character: window.zkbFavorites || [], corporation: [], alliance: [] };
    return {
        character: new Set((favoritesByScope.character || []).map(Number)),
        corporation: new Set((favoritesByScope.corporation || []).map(Number)),
        alliance: new Set((favoritesByScope.alliance || []).map(Number)),
    };
}

function favoriteStarsForScope(killID, scope) {
    if (scope === "character") return $(".fav-star-" + killID + ", .fav-star-character-" + killID);
    return $(".fav-star-" + scope + "-" + killID);
}

function getFavoriteStarInfo(element) {
    const classes = (element.className || '').split(/\s+/);
    for (const className of classes) {
        let match = className.match(/^fav-star-(character|corporation|alliance)-(\d+)$/);
        if (match) return { scope: match[1], killID: Number(match[2]) };
    }
    for (const className of classes) {
        let match = className.match(/^fav-star-(\d+)$/);
        if (match) return { scope: "character", killID: Number(match[1]) };
    }
    return null;
}

function applyFavoriteStarState(stars, scope, isFavorite) {
    const colors = { character: "#FDBC2C", corporation: "#37d05c", alliance: "#4aa3ff" };
    const emptyColors = { character: "#d0d0d0", corporation: "#37d05c", alliance: "#4aa3ff" };
    stars.css("color", isFavorite ? colors[scope] : emptyColors[scope]);
    stars.toggleClass("fas", isFavorite);
    stars.toggleClass("far", !isFavorite);
    stars.closest(".favorite").attr("aria-pressed", isFavorite ? "true" : "false");
}

function pubsub(channel, forceSend, generation)
{
    if (!channel) return;
    if (generation !== undefined && generation !== pubsubGeneration) return;

    const alreadySubscribed = pubsubs.includes(channel);
    if (!alreadySubscribed) pubsubs.push(channel);
    if (alreadySubscribed && !forceSend) return;
    if (!ws || ws.readyState !== 1) return;

    try {
        ws.send(JSON.stringify({'action':'sub', 'channel': channel}));
        console.log("subscribing to " + channel);
    } catch (e) {
        const retryGeneration = pubsubGeneration;
        setTimeout(function() { pubsub(channel, true, retryGeneration); }, 150);
    }
}

function unpubsub(channel, generation)
{
    if (!channel) return;
    if (isPersistentPubsub(channel)) return;
    if (generation !== undefined && generation !== pubsubGeneration) return;

    try {
        ws.send(JSON.stringify({'action':'unsub', 'channel': channel}));
        console.log("unsubscribing from " + channel);
    } catch (e) {
        const retryGeneration = pubsubGeneration;
        setTimeout(function() { unpubsub(channel, retryGeneration); }, 150);
    }
}

function curday()
{
    today = new Date();
    var dd = today.getDate();
    var mm = today.getMonth()+1; //As January is 0.
    var yyyy = today.getFullYear();

    if(dd<10) dd='0'+dd;
    if(mm<10) mm='0'+mm;
    return (yyyy+mm+dd);
};

function commentUpVote(pageID, commentID) 
{
    if (showAds == 0 || typeof fusetag != "undefined") {
  $.ajax({
    url: "/cache/bypass/comment/" + pageID + "/" + commentID + "/up/",
    method: "POST",
    data: {}, // add payload here if needed
    success: function(response) {
      $("#commentblock").html(response);
    },
    error: function(xhr, status, err) {
      console.error("POST failed:", status, err);
    }
  });
    }
}

var adnumber = 0;
var adfailcount = 0;
var adsLoadScheduled = false;
var adsLoaded = false;
var adsActivated = false;
function loadads() {
    if (adsLoaded) return;
    adsLoaded = true;
    $("#messagedad").remove();
    const adblocks = $(".publift:visible").filter(function () {
        return (($(this).attr("data-publift") || '').trim().length > 0);
    });
    adnumber = adblocks.length;
    adblocks.each(function () {
        const elem = $(this);
        const fuse = elem.attr("data-publift") || '';
        elem.load('/cache/1hour/publift/' + fuse + '/', adblockloaded);
    });
}

function scheduleAdsLoad() {
    if (adsLoadScheduled || adsLoaded) return;
    adsLoadScheduled = true;
    const start = function () { adsLoadScheduled = false; loadads(); };
    if (window.requestIdleCallback) requestIdleCallback(start, { timeout: 2000 });
    else setTimeout(start, 1000);
}

var bottomad = null;
async function adblockloaded() {
    adnumber--;
	if (adnumber <= 0 && !adsActivated) {
        adsActivated = true;
		if (typeof fusetag != "undefined") {
            try {
                fusetag.loadSlots();
                if (fusetag.loadSlots.toString().includes('native')) throw '1';
                let res =  await fetch('/check.aspx?adid=');
                if (res.status != 403) throw '2';
                startWebSocket();
            } catch (e) {
                console.error(e);
                gtag('event', 'adblocked', 'detectAdblock blocked');
                $(".liveupdates").addClass('hidden');
                $("#noliveupdates").removeClass("hidden");
            }
		} else {
			showAdblockedMessage();
		}
    }
}

function showAdblockedMessage() {
    if ($("#publifttop").html() == "") {
        gtag('event', 'adblocked', 'detectAdblock blocked');
        let html = '';
        //if (promoURI != '') html = `<div style='max-height: 130px; max-width: 100%;'><a href="${promoURI}" target="_blank" rel="noopener noreferrer"><img style='max-height: 130px; max-width: 100%;' src="${promoImage1}" alt="Promotional Image" />User code "zkill" for 3% Off!</a></div>`;
        //else html = '<h4>AdBlocker Detected! :(</h4><p>Please support zKillboard by disabling your adblocker.<br/><a href="/information/payments/">Or block them with ISK and get a golden wreck too.</a></p>';
        $("#publifttop").html(html);
        if (ws) ws.close();
        $(".liveupdates").addClass('hidden');
        $("#noliveupdates").removeClass("hidden");
    }
}

var now = time();
var today = now - (now % 86400);
var week = now - (now % 604800);

function time() {
return Math.floor(Date.now() / 1000);
}

// gtcplex320.jpg  gtcplex728.jpg  merch320.jpg  merch728.jpg
var banner_links = ['https://markeedragon.com/eve/zkill', 'https://www.zazzle.com/store/zkillboard/products'];
var banners_sm = ['/img/banners/gtcplex320.jpg', '/img/banners/merch320.jpg'];
var banners_lg = ['/img/banners/gtcplex728.jpg?1', '/img/banners/merch728.jpg'];
var ob_firstcall = true;
function otherBanners() {
return;
if (ob_firstcall) {
ob_firstcall = false;
return setTimeout(otherBanners, 6000);
}
if ($("#messagedad").length == 0) return;

var minute = new Date().getMinutes();
var mod = minute % 2; // number of other banners
$('#otherBannerAnchor').attr('href', banner_links[mod]);
$('#otherBannerImg').attr('src', banners_lg[mod]);
$("#otherBannerDiv").css('display', 'block');
setTimeout(otherBanners, Math.min(30000, 1000 * (61 - new Date().getSeconds())));
}

/*
   <h4>zKillboard does NOT automatically get all killmails</h4><p>zKillboard does not get all killmails automatically. CCP does not make killmails public. They must be provided by various means.</p><ul><li>Someone manually posts the killmail.</li><li>A character has authorized zKillboard to retrieve their killmails.</li><li>A corporation director or CEO has authorized zKillboard to retrieve their corporation\'s killmails.</li><li>War killmail (victim and final blow have a Concord sanctioned war with each other)</li></ul><p>The killmail API works just like killmails do in game. The victim gets the killmail, and the person with the finalblow gets the killmail. Therefore, for zKillboard to be able to retrieve the killmail via API it must have the character or corporation API submitted for the victim or the person with the final blow. If an NPC gets the final blow, the last character to aggress to the victim will receive the killmail and credit for the final blow.</p><p>Remember, every PVP killmail has two sides, the victim and the aggressors. Victims often don\'t want their killmails to be made public, however, the aggressors do.</p>
 */

function showAdder(showAdd, type, id, doTN) {
    if (doTN) pubsub('tracker:' + type + ':' + id);
    return (showAdd && ($("#tracker-remove-" + type + "-" + id).removeClass("hidden d-none").length == 0));
}

function statsboxUpdate(stats) {
    const statsbox = document.getElementById('statsbox');
    if (!statsbox || statsbox.dataset.entity != stats.type.replace(/ID$/, '') + ':' + stats.id) return;
    if (stats.type == 'systemID') stats.type = 'solarSystemID';
    else if (stats.type == 'shipID') stats.type = 'shipTypeID';
    $.get('/cache/tagged/stats/?type=' + stats.type + '&id=' + stats.id, function(values) {
        if (statsbox.isConnected) setStatsboxValues(values);
    });
}

function setStatsboxValues(stats) {
    Object.keys(stats).forEach((e) => $('#' + e).attr('raw', stats[e]) )
        doFormats();
    if (typeof updateStats == 'function') updateStats(stats);
}

function doFormats() {
    $("[format='format-int'], [data-format='format-int']").each(function() { t = $(this); doFieldUpdate(t, Number(getRawValue(t) || 0).toLocaleString()); });
    $("[format='format-int-once'], [data-format='format-int-once']").each(function() { t = $(this); doFieldUpdate(t, Number(getRawValue(t) || 0).toLocaleString()); removeFormatMarker(t); });
    $("[format='format-pct-once'], [data-format='format-pct-once']").each(function() { t = $(this); doFieldUpdate(t, (Number(getRawValue(t) || 0) + '%').toLocaleString()); removeFormatMarker(t); });

    $("[format='format-dec1'], [data-format='format-dec1']").each(function() { t = $(this); doFieldUpdate(t, parseFloat(getRawValue(t)).toLocaleString(undefined, {minimumFractionDigits: 1, maximumFractionDigits:1} )); });
    $("[format='format-isk'], [data-format='format-isk']").each(function() { t = $(this); doFieldUpdate(t, formatISK(Number(getRawValue(t)))) });

    $("[format='format-dec2-once'], [data-format='format-dec2-once']").each(function() { t = $(this); doFieldUpdate(t, parseFloat(getRawValue(t)).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2} )); removeFormatMarker(t); });
    $("[format='format-dec2-once-i'], [data-format='format-dec2-once-i']").each(function() { t = $(this); doFieldUpdate(t, parseFloat(getRawValue(t)).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2} ) + ' ISK'); removeFormatMarker(t); });
    $("[format='format-isk-once'], [data-format='format-isk-once']").each(function() { t = $(this); doFieldUpdate(t, formatISK(Number(getRawValue(t)))); removeFormatMarker(t); });
    $("[format='format-isk-once-i'], [data-format='format-isk-once-i']").each(function() { t = $(this); doFieldUpdate(t, formatISK(Number(getRawValue(t))) + ' ISK'); removeFormatMarker(t); });
    $("#statsbox td[raw='-'], #statsbox td[data-raw='-']").text('-');
}

function doFieldUpdate(f, v) {
    const raw = getRawValue(f);
    if (raw == '' || raw == '-' || raw == undefined) return;
    if (v == 'NaN') v = '';

    if (f.text() == String(v)) return;

    // Hidden tabs can queue animations and replay them on focus; update immediately instead.
    if (document.hidden || (typeof document.hasFocus === 'function' && !document.hasFocus())) {
        f.stop(true, true).text(v).css('opacity', 1);
        return;
    }

    let o = $(f).attr('flash') == undefined ? 1 : 0;
    f.stop(true, true).animate({opacity: o}, 100, function() {
            $(this).text(v).animate({opacity: 1}, 100);
            })
}

function getRawValue(f) {
    const raw = f.attr('raw');
    return raw == undefined ? f.attr('data-raw') : raw;
}

function removeFormatMarker(f) {
    f.removeAttr('format').removeAttr('data-format');
}

const formatIskIndex = ['', 'k', 'm', 'b', 't', 'k t', 'm t', 'b t'];
function formatISK(value, decimals = 2) {
    if (value < 10000) return value.toLocaleString();
    let i = 0;
    while (value > 999.99) {
        value = value / 1000;
        i++;
    }
    return value.toLocaleString(undefined, {minimumFractionDigits: decimals, maximumFractionDigits: decimals}) + formatIskIndex [i];
}

function assignRowColor() {
    document.querySelectorAll('.kltbd').forEach(function(el) {
        assignGreenRed.call(el);
    });
    document.querySelectorAll('.war-kill-card.tr-killmail').forEach(function(el) {
        assignKillListRowV2Color.call(el);
    });
}

function assignGreenRed() {
    // URI split could be done at the global level, but page URI might change so we're keeping it here
    let urisplit = window.location.pathname.split('/');
    if (urisplit.length < 4 || urisplit[2] == '') return;
    let vicid = urisplit[2];

    const row = this;
    row.classList.remove('kltbd', 'winwin', 'error');
    let vics = row.getAttribute('data-vics') || row.getAttribute('vics');
    if (vics == '') return;
    vics = vics.split(',');

    for (let i = 0; i < vics.length; i++) if (vicid == vics[i]) {
        const removeIcon = document.querySelector('#kill-' + (row.getAttribute('data-kill-id') || row.getAttribute('killID')) + ' .fa-times');
        if (removeIcon) removeIcon.classList.remove('d-none');
        row.classList.add('error');
        return;
    }

    const okIcon = document.querySelector('#kill-' + (row.getAttribute('data-kill-id') || row.getAttribute('killID')) + ' .fa-check');
    if (okIcon) okIcon.classList.remove('d-none');
    row.classList.add('winwin');
}

function assignKillListRowV2Color() {
    const row = this;
    const body = row.closest('[data-zkb-attacker-ids]');
    if (!body) return;

    const attackerIDs = (body.getAttribute('data-zkb-attacker-ids') || '').split(',').filter(Boolean);
    if (attackerIDs.length == 0) return;

    const vics = (row.getAttribute('data-vics') || row.getAttribute('vics') || '').split(',').filter(Boolean);
    if (vics.length == 0) return;

    let victimIsAttacker = false;
    for (let i = 0; i < vics.length; i++) {
        if (attackerIDs.indexOf(vics[i]) >= 0) {
            victimIsAttacker = true;
            break;
        }
    }

    const victimSide = row.querySelector('.war-kill-victim');
    const finalBlowSide = row.querySelector('.war-kill-finalblow');
    row.classList.remove('war-kill-victim-attacker', 'war-kill-victim-defender', 'war-kill-victim-unknown');
    if (victimSide) victimSide.classList.remove('war-kill-side-attacker', 'war-kill-side-defender', 'war-kill-side-unknown');
    if (finalBlowSide) finalBlowSide.classList.remove('war-kill-side-attacker', 'war-kill-side-defender', 'war-kill-side-unknown');

    row.classList.add(victimIsAttacker ? 'war-kill-victim-attacker' : 'war-kill-victim-defender');
    if (victimSide) victimSide.classList.add(victimIsAttacker ? 'war-kill-side-attacker' : 'war-kill-side-defender');
    if (finalBlowSide) finalBlowSide.classList.add(victimIsAttacker ? 'war-kill-side-defender' : 'war-kill-side-attacker');
}

function fixCCPsBrokenImages() {
    $("img[shipimageerror='true']").each(function() { let t = $(this);  let src = t.attr('src'); console.log('fixing', src); t.attr('src', src.replace('render', 'icon')).removeAttr('shipimageerror'); });
}

function updateTqStatus(tqStatus, count) { 
    setLiveCounter($('#tqCount'), count);
    let detail = 'TQ ', clss = 'green';

    if (tqStatus != 'ONLINE') clss = 'red';

    $("#tqStatusDetail").text(detail);
    $("#tqStatus").removeClass("red").removeClass("green").addClass(clss);
}

const dlsOptions = {
    '0': 'ASAP - Killmails will post as they are received.',
    '1': '1 hour - killmails will post when they are 1 hour old.',
    '2': '3 hours - killmails will post when they are 3 hours old.',
    '3': '8 hours - killmails will post when they are 8 hours old. ',
    '4': '24 hours - killmails will post when they are 24 hours old.',
    '5': '72 hours - killmails will post when they are 72 hours (3 days) old.'
}

const defaultSSOScopes = [
    'esi-killmails.read_killmails.v1',
    'esi-killmails.read_corporation_killmails.v1',
    'esi-fittings.write_fittings.v1'
];

function updateDLS(e) {
    let slider = $(this);
    let val = parseInt(slider.val() || 0, 10);
    if (Number.isNaN(val) || val < 0 || val > 5) val = 0;

    $('#dls-slider').val(val);
    $('#login-delay-slider').val(val);
    $("#dls-value").text(dlsOptions[val]);
    $("#login-delay-value").text(dlsOptions[val]);
    $("#dls-login").attr('href', `/ccpoauth2/${val}/`);
}

function parseDelayFromAuthPath(urlPath) {
    if (!urlPath) return null;
    const parts = String(urlPath).split('?')[0].match(/^\/ccpoauth2\/(\d+)\/?$/);
    if (!parts || !parts[1]) return null;
    const parsed = parseInt(parts[1], 10);
    if (Number.isNaN(parsed) || parsed < 0 || parsed > 5) return null;
    return parsed;
}

function interceptLoginClick(e) {
    if (e.which && e.which !== 1) return;
    if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;

    const href = $(this).attr('href') || '/ccpoauth2/';
    if (!href.startsWith('/ccpoauth2/')) return;
    if (href.startsWith('/ccpoauth2-')) return;

    e.preventDefault();
    openLoginOptionsModal(href);
}

function interceptLoginSubmit(e) {
    const action = $(this).attr('action') || '/ccpoauth2/';
    if (!action.startsWith('/ccpoauth2/')) return;

    e.preventDefault();
    openLoginOptionsModal(action);
}

function openLoginOptionsModal(loginTarget) {
    const modal = $('#loginOptionsModal');
    if (modal.length == 0) {
        window.location = loginTarget;
        return;
    }

    const delayFromTarget = parseDelayFromAuthPath(loginTarget);
    const currentDelay = parseInt($('#dls-slider').val() || 0, 10);
    const delay = delayFromTarget == null ? currentDelay : delayFromTarget;
    $('#login-delay-slider').val(delay);
    updateDLS.call($('#login-delay-slider'));

    modal.find('.login-scope').prop('checked', true);
    syncLoginScopeAllCheckbox();
    showModal('#loginOptionsModal');
}

function continueLoginWithOptions() {
    const delay = parseInt($('#login-delay-slider').val() || 0, 10);
    const selectedScopes = [];
    $('#loginOptionsModal .login-scope:checked').each(function() {
        selectedScopes.push($(this).val());
    });

    let loginURL = `/ccpoauth2/${delay}/`;
    const scopes = selectedScopes.length > 0 ? selectedScopes : ['publicData'];
    if (scopes.join(',') !== defaultSSOScopes.join(',')) {
        loginURL += `?scopes=${encodeURIComponent(scopes.join(','))}`;
    }

    window.location = loginURL;
}

function loginScopeAllChange() {
    const checked = $(this).is(':checked');
    $('#loginOptionsModal .login-scope').prop('checked', checked);
    syncLoginScopeAllCheckbox();
}

function syncLoginScopeAllCheckbox() {
    const scopes = $('#loginOptionsModal .login-scope');
    const checkedCount = scopes.filter(':checked').length;
    const totalCount = scopes.length;
    const allScopes = $('#login-scope-all');

    allScopes.prop('checked', totalCount > 0 && checkedCount === totalCount);
    allScopes.prop('indeterminate', checkedCount > 0 && checkedCount < totalCount);
}

console.log('common.js loaded');

function stopPropagation(e) {
    e.stopPropagation();
}


function showToast(message, duration = 3000) {
	// Ensure a container exists
	let container = document.getElementById('toast-container');
	if (!container) {
		container = document.createElement('div');
		container.id = 'toast-container';
		document.body.appendChild(container);
	}

	// Create toast element
	const toast = document.createElement('div');
	toast.className = 'toast';
	toast.textContent = message;

	container.appendChild(toast);

	setTimeout(() => { toast.classList.add('show'); }, 10);

	// Hide and remove after duration
	setTimeout(() => { hideToast(toast); }, duration);
	return toast;
}

function hideToast(toast) {
	if (!toast || !toast.parentNode) return;

	toast.classList.remove('show');
	setTimeout(function() {
		const container = toast.parentNode;
		if (container) {
			toast.remove();
			if (container.id === 'toast-container' && container.children.length === 0) container.remove();
		}
	}, 200);
}

let setTimeTimeoutHandle = null;
function setTime() {
	clearTimeout(setTimeTimeoutHandle);
	const now = new Date();
	const time = now.toUTCString().slice(17, 22) + " UTC";
	const el = document.getElementById("my_clock");
	if (el.textContent === time) return;
	el.textContent = time;

	// now determine approximate sleep time until the next minute
	const seconds = now.getUTCSeconds();
	let sleepTime = (60 - seconds) * 1000 + 50; // add a small buffer
	setTimeTimeoutHandle = setTimeout(setTime, sleepTime);
}

let esiInfoDb;

function getEsiInfoDb() {
    if (esiInfoDb) return esiInfoDb;
    if (!window.indexedDB) return Promise.resolve(null);

    esiInfoDb = new Promise(function(resolve) {
        let request = window.indexedDB.open('zkillboard-scanalyzer');
        request.onupgradeneeded = function() {
            request.result.createObjectStore('esi', {keyPath: 'key'});
        };
        request.onsuccess = function() { resolve(request.result); };
        request.onerror = function() { resolve(null); };
        request.onblocked = function() { resolve(null); };
    });
    return esiInfoDb;
}

async function getCachedEsiInfo(keys) {
    if (keys.length == 0) return {};
    let db = await getEsiInfoDb();
    if (!db) return {};

    return new Promise(function(resolve) {
        let values = {};
        let transaction = db.transaction('esi', 'readwrite');
        let store = transaction.objectStore('esi');
        for (let key of keys) {
            let request = store.get(key);
            request.onsuccess = function() {
                let value = request.result;
                if (value && value.expiresAt > Date.now()) values[key] = value.data;
                else if (value) store.delete(key);
            };
        }
        transaction.oncomplete = function() { resolve(values); };
        transaction.onerror = function() { resolve({}); };
        transaction.onabort = function() { resolve({}); };
    });
}

async function cacheEsiInfo(values) {
    if (values.length == 0) return;
    let db = await getEsiInfoDb();
    if (!db) return;

    return new Promise(function(resolve) {
        let transaction = db.transaction('esi', 'readwrite');
        let store = transaction.objectStore('esi');
        for (let value of values) {
            store.put({key: value.key, data: value.data, expiresAt: Date.now() + 86400000});
        }
        transaction.oncomplete = function() { resolve(); };
        transaction.onerror = function() { resolve(); };
        transaction.onabort = function() { resolve(); };
    });
}

function hamsterNoZkill() {
	if (Math.floor(Math.random() * 1000000) != 0 || document.getElementById('zkb-easter-egg')) return;

	const hamster = document.createElement('a');
	hamster.id = 'zkb-easter-egg';
	hamster.className = 'position-fixed top-0 start-0';
	hamster.style.zIndex = 1090;
	hamster.href = 'https://www.youtube.com/watch?v=TcHfYy_HbUo';
	hamster.target = '_blank';
	hamster.rel = 'noopener noreferrer';
	hamster.setAttribute('aria-label', 'Easter egg');

	const image = document.createElement('img');
	image.src = '/img/hamster-no-zkill.gif';
	image.alt = '';
	image.className = 'd-block';
	image.width = 112;
	image.height = 112;
	hamster.appendChild(image);
	document.body.appendChild(hamster);

	const maxY = Math.max(0, window.innerHeight - image.height);
	const startY = Math.floor(Math.random() * (maxY + 1));
	const endY = Math.floor(Math.random() * (maxY + 1));
	const animation = hamster.animate([
		{transform: `translate(-112px, ${startY}px)`},
		{transform: `translate(calc(100vw + 112px), ${endY}px)`},
	], {
		duration: 12000,
		easing: 'linear',
	});
	animation.onfinish = function () {
		hamster.remove();
	};
}
