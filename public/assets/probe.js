(function () {
    const DEFAULT_REFRESH_MS = 15000;
    const MIN_REFRESH_MS = 750;
    const REFRESH_CUSHION_MS = 500;

    let i18n = {};
    let refreshTimer = null;
    let movementTickTimer = null;
    let movementCancelTimer = null;
    let loadInProgress = false;
    let probeImprovements = null;
    let probeImprovementsLoadPromise = null;
    let probeList = null;
    let probeNotice = null;
    let currentProbeId = "";
    let logbookState = newLogbookState("");
    let logbookCoverage = null;

    window.addEventListener("VNGSectorCoverage", ({detail}) => {
        logbookCoverage = detail ? {
            sector: window.VNG.coordinate(detail.relativeCoordinates),
            status: detail.scutCoverageStatus,
        } : null;
        if (logbookState.probeId) {
            renderLogbookSharing();
        }
    });

    function withVng(callback) {
        if (window.VNG) {
            callback(window.VNG);
            return;
        }

        window.addEventListener("VNGReady", () => callback(window.VNG), {"once": true});
    }

    function translate(key, fallback) {
        return window.VNG.t(i18n, key, fallback);
    }

    function probeStatusLabel(status) {
        return {
            "idle": translate("probeStatusIdle", "Idle"),
            "preparing": translate("probeStatusPreparing", "Preparing"),
            "accelerating": translate("probeStatusAccelerating", "Accelerating"),
            "cruising": translate("probeStatusCruising", "Cruising"),
            "decelerating": translate("probeStatusDecelerating", "Decelerating"),
            "arrived": translate("probeStatusArrived", "Arrived"),
            "dead": translate("probeStatusDead", "Out of service"),
            "destroyed": translate("probeStatusDestroyed", "Destroyed"),
            "trapped_by_black_hole": translate("probeStatusTrappedByBlackHole", "Trapped by a black hole"),
        }[status] || status || "-";
    }

    function sensorModeLabel(mode) {
        return {
            "normal": translate("sensorModeNormal", "Normal"),
            "degraded": translate("sensorModeDegraded", "Degraded"),
            "blind": translate("sensorModeBlind", "Blind"),
        }[mode] || mode || "-";
    }

    function formatDuration(seconds) {
        return window.VNG.duration(seconds, translate);
    }

    function clearRefreshTimer() {
        if (refreshTimer !== null) {
            window.clearTimeout(refreshTimer);
            refreshTimer = null;
        }
    }

    function clearMovementTimer() {
        if (movementTickTimer !== null) {
            window.clearTimeout(movementTickTimer);
            movementTickTimer = null;
        }
    }

    function clearMovementCancelTimer() {
        if (movementCancelTimer !== null) {
            window.clearTimeout(movementCancelTimer);
            movementCancelTimer = null;
        }
    }

    function renderMovementCancelControl(probe) {
        const control = document.getElementById("probe-movement-cancel-control");
        if (!control) {
            return;
        }

        clearMovementCancelTimer();
        const movement = probe && probe.movement ? probe.movement : null;
        const preparationDurationMs = Number(control.dataset.preparationDurationMs);
        const startedAt = Date.parse(movement && movement.startedAt || "");
        const preparationEndsAt = startedAt + preparationDurationMs;
        const canCancel = movement
            && (movement.phase || movement.status) === "preparing"
            && Number.isFinite(startedAt)
            && Number.isFinite(preparationDurationMs)
            && preparationDurationMs > 0
            && Date.now() < preparationEndsAt;

        control.hidden = !canCancel;
        if (!canCancel) {
            return;
        }
        const movementKey = String(movement.startedAt || "");
        if (control.dataset.movementStartedAt !== movementKey) {
            control.dataset.movementStartedAt = movementKey;
            const status = document.getElementById("probe-movement-cancel-status");
            if (status) {
                status.textContent = "";
            }
        }
        movementCancelTimer = window.setTimeout(() => {
            control.hidden = true;
            movementCancelTimer = null;
        }, Math.max(0, preparationEndsAt - Date.now()));
    }

    async function cancelMovement() {
        const control = document.getElementById("probe-movement-cancel-control");
        const button = document.getElementById("probe-movement-cancel");
        const status = document.getElementById("probe-movement-cancel-status");
        if (!control || control.hidden || !button || !currentProbeId
            || !window.confirm(translate("cancelMovementConfirm", "Cancel this movement and remain in the current sector?"))) {
            return;
        }

        button.disabled = true;
        if (status) {
            status.textContent = translate("cancellingMovement", "Cancelling movement...");
        }
        try {
            await window.VNG.apiJson("/api/probe/" + encodeURIComponent(currentProbeId) + "/move", {"method": "DELETE"});
            control.hidden = true;
            await loadProbe();
        } catch (error) {
            if (status) {
                status.textContent = error && error.message ? error.message : translate("requestDenied", "Request denied");
            }
        } finally {
            button.disabled = false;
        }
    }

    const logbookNode = name => document.getElementById("probe-logbook-" + name);
    const logbookText = key => translate("logbook" + key, "");

    function logbookApiPath(state, suffix) {
        return explicitProbePatchPath(state.probeId) + suffix;
    }

    function logbookPagePath(state, page) {
        return logbookApiPath(state, "/logbook-page/" + encodeURIComponent(page.id));
    }

    function logbookChanges() {
        const form = logbookNode("form");
        const changes = {};
        for (const field of ["title", "content"]) {
            const input = form.elements[field];
            if (logbookState.mode === "create" || input.value !== input.defaultValue) {
                changes[field] = input.value;
            }
        }
        return changes;
    }

    function setLogbookForm(mode) {
        const form = logbookNode("form");
        logbookState.mode = mode;
        logbookState.comparing = false;
        form.hidden = !mode;
        for (const field of ["title", "content"]) {
            form.elements[field].readOnly = false;
            form.elements[field].defaultValue = mode === "edit" ? logbookState.page[field].replace(/\r\n?/g, "\n") : "";
        }
        form.reset();
        if (mode) {
            form.elements.title.focus();
        }
    }

    function renderLogbookSharing() {
        const state = logbookState;
        const editing = Boolean(state.mode);
        const creating = state.mode === "create";
        const page = creating ? null : state.page;
        const isPublic = page?.public === true;
        const dirty = editing && Object.keys(logbookChanges()).length > 0;
        const badge = logbookNode("visibility");
        badge.hidden = !page && !creating;
        badge.textContent = logbookText(isPublic ? "Public" : "Private");
        badge.classList.toggle("is-public", isPublic);

        const share = logbookNode("share");
        share.hidden = !page;
        share.textContent = logbookText(isPublic ? "Withdraw" : "Publish");
        share.disabled = state.busy || !state.available || (!isPublic && (dirty || state.conflict));
        const scope = logbookNode("scope");
        let text = "";
        if (isPublic && state.available) {
            const coverage = state.sector && state.sector === logbookCoverage?.sector ? logbookCoverage.status : null;
            text = logbookText(coverage === "covered" ? "Network" : coverage === "uncovered" ? "Local" : "Unknown");
            if (editing) {
                text += " · " + logbookText("PublicEdit");
            }
        } else if (dirty && !isPublic) {
            text = logbookText("SaveFirst");
        }
        scope.textContent = text;
        scope.hidden = !text;
        logbookNode("form").querySelector("button[type=submit]").disabled =
            state.busy || !state.available || state.conflict || !dirty;
    }

    function renderLogbook() {
        const state = logbookState;
        const editing = Boolean(state.mode);
        const blocked = state.busy || !state.available;
        const page = state.page;
        const suspend = logbookNode("suspend");
        suspend.disabled = blocked || typeof state.suspend !== "boolean";
        suspend.checked = state.suspend === true;
        const list = logbookNode("list");
        list.disabled = blocked || editing || !state.pages.length;
        list.replaceChildren(...state.pages.map((item, index) => {
            const offset = state.start + index;
            const label = logbookText(item.public ? "Public" : "Private");
            return new Option((offset + 1) + " · " + label + " · " + item.title, String(offset), false, offset === state.offset);
        }));
        logbookNode("prev").disabled = blocked || editing || state.offset <= 0;
        logbookNode("next").disabled = blocked || editing || state.offset + 1 >= state.total;
        logbookNode("add").disabled = blocked || editing || Boolean(state.conflict);
        logbookNode("edit").disabled = blocked || editing || !page;
        logbookNode("delete").disabled = blocked || editing || !page;
        logbookNode("cancel").disabled = state.busy;
        logbookNode("review").hidden = !state.conflict;
        logbookNode("review").disabled = blocked;
        const title = logbookNode("title");
        title.textContent = state.mode === "create" ? logbookText("AddPage")
            : page ? page.title : logbookText(state.busy ? "Loading" : "EmptyTitle");
        const content = logbookNode("content");
        content.hidden = editing && !state.comparing;
        if (page) {
            const position = document.createElement("p");
            position.className = "probe-logbook-position";
            position.textContent = (state.offset + 1) + "/" + state.total;
            const body = document.createElement("p");
            body.className = "probe-logbook-page-content";
            body.textContent = page.content;
            content.replaceChildren(position, body);
        } else {
            content.textContent = logbookText(state.busy ? "Loading" : state.available ? "EmptyContent" : "Unavailable");
        }
        const status = logbookNode("status");
        const notice = state.blockReason || state.notice || state.conflict;
        status.hidden = !notice;
        status.textContent = notice ? logbookText(notice) : "";
        status.classList.toggle("probe-logbook-status-error", Boolean(state.conflict || state.blockReason || state.notice === "Failed"));
        renderLogbookSharing();
    }

    function scheduleRefresh(delayMs) {
        clearRefreshTimer();
        refreshTimer = window.setTimeout(loadProbe, delayMs);
    }

    function movementRemainingHtml(movement, observedAt) {
        const secondsRemaining = Number(movement && movement.secondsRemaining);
        if (!Number.isFinite(secondsRemaining)) {
            return window.VNG.escapeHtml(formatDuration(secondsRemaining));
        }

        const endAt = observedAt + Math.max(0, secondsRemaining) * 1000;
        return "<span class=\"probe-movement-remaining-value\" data-movement-end-at=\""
            + window.VNG.escapeHtml(String(endAt)) + "\">"
            + window.VNG.escapeHtml(formatDuration(secondsRemaining))
            + "</span>";
    }

    function updateLiveMovementRemainingValues() {
        const nodes = Array.from(document.querySelectorAll("#probe-summary .probe-movement-remaining-value[data-movement-end-at]"));
        const now = Date.now();
        let hasPendingMovement = false;

        nodes.forEach((node) => {
            const endAt = Number(node.dataset.movementEndAt);
            if (!Number.isFinite(endAt)) {
                return;
            }

            const remainingSeconds = Math.max(0, Math.ceil((endAt - now) / 1000));
            node.textContent = formatDuration(remainingSeconds);
            if (remainingSeconds > 0 && now < endAt) {
                hasPendingMovement = true;
            }
        });

        movementTickTimer = hasPendingMovement
            ? window.setTimeout(updateLiveMovementRemainingValues, 1000)
            : null;
    }

    function scheduleLiveMovementUpdates() {
        clearMovementTimer();
        const hasMovementCounter = document.querySelector("#probe-summary .probe-movement-remaining-value[data-movement-end-at]");
        if (!hasMovementCounter) {
            return;
        }

        updateLiveMovementRemainingValues();
    }

    function deuteriumMaxHint(probe) {
        const maxDeuterium = Number(probe && probe.fuel ? probe.fuel.maxDeuterium : NaN);
        if (!Number.isFinite(maxDeuterium) || maxDeuterium <= 100) {
            return "";
        }

        return "max " + window.VNG.numberValue(maxDeuterium);
    }

    function renderDeuteriumMaxHint(probe) {
        const hint = deuteriumMaxHint(probe);
        if (hint === "") {
            return;
        }

        const metric = document.querySelector("#probe-summary [data-metric=\"deuterium\"]");
        if (!metric) {
            return;
        }

        const node = document.createElement("small");
        node.className = "metric-secondary";
        node.textContent = hint;
        metric.appendChild(node);
    }

    function loadProbeImprovementsOnce() {
        if (probeImprovementsLoadPromise === null) {
            probeImprovementsLoadPromise = window.VNG.apiJson(window.VNG.probeApiPath("/probe-improvements-available"), {"method": "GET"})
                .then((data) => {
                    probeImprovements = Array.isArray(data && data.improvements)
                        ? data.improvements
                        : [];
                })
                .catch(() => {
                    probeImprovements = [];
                });
        }

        return probeImprovementsLoadPromise;
    }

    function installedProbeImprovements() {
        return (Array.isArray(probeImprovements) ? probeImprovements : [])
            .filter((improvement) => improvement && improvement.done === true);
    }

    function probeImprovementName(improvement) {
        return String(improvement && (improvement.name || improvement.id) || "");
    }

    function probeImprovementSummary() {
        const installed = installedProbeImprovements();
        if (installed.length === 0) {
            return translate("noInstalledProbeImprovement", "None");
        }

        const visibleNames = installed.slice(0, 2)
            .map(probeImprovementName)
            .filter(Boolean);
        const extraCount = installed.length - visibleNames.length;
        const suffix = extraCount > 0 ? " +" + window.VNG.numberValue(extraCount) : "";

        return (visibleNames.join(", ") || window.VNG.numberValue(installed.length)) + suffix;
    }

    function probeImprovementDetail() {
        const installed = installedProbeImprovements();
        if (installed.length <= 2) {
            return null;
        }

        return window.VNG.detailList(installed.map((improvement) => ({
            "label": probeImprovementName(improvement),
            "value": String(improvement && improvement.description || improvement && improvement.id || ""),
        })));
    }

    function listedProbes() {
        return Array.isArray(probeList && probeList.probes) ? probeList.probes : [];
    }

    function probeSummary(probeId) {
        const id = String(probeId || "");

        return listedProbes().find((probe) => String(probe && probe.id || "") === id) || null;
    }

    function explicitProbePatchPath(probeId) {
        return "/api/probe/" + encodeURIComponent(String(probeId || ""));
    }

    function probeTypeLabel(isDefault) {
        return isDefault
            ? translate("probeTypeDefault", "Probe")
            : translate("probeTypeDrone", "drone");
    }

    function currentProbeState(probe) {
        const summary = probeSummary(probe && probe.id);
        const selectedProbeId = typeof window.VNG.selectedProbeId === "function" ? window.VNG.selectedProbeId() : "";
        const isDefault = summary
            ? summary.isDefault === true
            : (!selectedProbeId && probe && probe.status !== "out_of_scut_range");
        const isReachable = summary
            ? summary.isReachable !== false
            : (probe && probe.status !== "out_of_scut_range");

        return {isDefault, isReachable};
    }

    function reachableDrones(currentProbeId) {
        return listedProbes().filter((probe) => (
            probe
            && String(probe.id || "") !== String(currentProbeId || "")
            && probe.isDefault !== true
            && probe.isReachable !== false
        ));
    }

    function selectedDroneOptions(drones, selectedId) {
        return "<option value=\"\">" + window.VNG.escapeHtml(translate("selectDroneProbe", "Select a drone")) + "</option>"
            + drones.map((probe) => {
                const id = String(probe && probe.id || "");
                const name = probe && probe.name ? probe.name : ("Probe #" + id);

                return "<option value=\"" + window.VNG.escapeHtml(id) + "\"" + (id === String(selectedId || "") ? " selected" : "") + ">"
                    + window.VNG.escapeHtml(name)
                    + "</option>";
            }).join("");
    }

    function renderProbeIdentity(data) {
        const container = document.getElementById("probe-identity");
        if (!container) {
            return;
        }

        const probe = data && data.probe ? data.probe : null;
        if (!probe || !probe.id) {
            container.innerHTML = "";
            return;
        }

        const previousRenameOpen = container.querySelector(".probe-settings-button")?.getAttribute("aria-expanded") === "true";
        const previousRenameValue = container.querySelector(".probe-rename-form input[name=\"name\"]")?.value;
        const previousInstanceOpen = container.querySelector(".probe-instance-accordion-trigger")?.getAttribute("aria-expanded") === "true";
        const previousDroneId = container.querySelector(".probe-instance-form select[name=\"probeId\"]")?.value || "";
        const state = currentProbeState(probe);
        const model = probe.model || probeSummary(probe.id)?.model || "generic";
        const drones = reachableDrones(probe.id);
        const renameOpen = previousRenameOpen && state.isReachable;
        const instanceOpen = previousInstanceOpen && state.isDefault;
        const renameValue = previousRenameValue !== undefined ? previousRenameValue : (probe.name || "");
        const selectedDroneId = drones.some((drone) => String(drone.id || "") === String(previousDroneId)) ? previousDroneId : "";
        const noticeHtml = probeNotice
            ? "<p class=\"probe-identity-notice probe-identity-notice-" + window.VNG.escapeHtml(probeNotice.type || "info") + "\">"
                + window.VNG.escapeHtml(probeNotice.text || "")
                + "</p>"
            : "";
        const instancePanelId = "probe-instance-panel-" + String(probe.id).replace(/[^a-zA-Z0-9_-]/g, "-");

        container.innerHTML = "<section class=\"probe-identity-block\">"
            + "<div class=\"probe-identity-header\">"
            + "<b class=\"probe-identity-name\">" + window.VNG.escapeHtml(probe.name || ("Probe #" + probe.id)) + "</b>"
            + "<button class=\"probe-settings-button manny-settings-button icon-button\" type=\"button\" aria-expanded=\"" + (renameOpen ? "true" : "false") + "\""
                + (state.isReachable ? "" : " disabled")
                + " title=\"" + window.VNG.escapeHtml(translate("probeSettings", "Probe settings")) + "\""
                + " aria-label=\"" + window.VNG.escapeHtml(translate("probeSettings", "Probe settings")) + "\">&#9881;</button>"
            + "</div>"
            + "<form class=\"probe-rename-form probe-inline-form\" data-probe-id=\"" + window.VNG.escapeHtml(String(probe.id)) + "\"" + (renameOpen ? "" : " hidden") + ">"
            + "<label>" + window.VNG.escapeHtml(translate("rename", "Rename")) + "<input name=\"name\" value=\"" + window.VNG.escapeHtml(renameValue) + "\" maxlength=\"40\"></label>"
            + "<button type=\"submit\">" + window.VNG.escapeHtml(translate("rename", "Rename")) + "</button>"
            + "</form>"
            + "<p class=\"probe-type-line\"><span>" + window.VNG.escapeHtml(translate("probeType", "Type")) + "</span><b>" + window.VNG.escapeHtml(probeTypeLabel(state.isDefault)) + "</b></p>"
            + "<p class=\"probe-type-line\"><span>" + window.VNG.escapeHtml(translate("probeModel", "Model")) + "</span><b>" + window.VNG.escapeHtml(model) + "</b></p>"
            + noticeHtml
            + (state.isDefault ? "<section class=\"probe-instance-accordion\">"
                + "<button class=\"probe-instance-accordion-trigger manny-action-accordion-trigger\" type=\"button\" aria-expanded=\"" + (instanceOpen ? "true" : "false") + "\" aria-controls=\"" + window.VNG.escapeHtml(instancePanelId) + "\">"
                + window.VNG.escapeHtml(translate("probeInstanceSwitch", "Instance switch"))
                + "</button>"
                + "<div id=\"" + window.VNG.escapeHtml(instancePanelId) + "\" class=\"probe-instance-accordion-panel manny-action-accordion-panel\"" + (instanceOpen ? "" : " hidden") + ">"
                + "<form class=\"probe-instance-form\" data-current-probe-id=\"" + window.VNG.escapeHtml(String(probe.id)) + "\">"
                + "<p>" + window.VNG.escapeHtml(translate("probeInstanceSwitchExplanation", "Réinstancier l’opérateur vers un drone")) + "</p>"
                + "<label><span>" + window.VNG.escapeHtml(translate("probeTypeDrone", "drone")) + "</span>"
                + "<select name=\"probeId\">" + selectedDroneOptions(drones, selectedDroneId) + "</select></label>"
                + "<button type=\"submit\"" + (selectedDroneId ? "" : " disabled") + ">" + window.VNG.escapeHtml(translate("probeInstanceSwitchValidate", "Transfer")) + "</button>"
                + "</form>"
                + "</div>"
                + "</section>" : "")
            + "</section>";
    }

    async function patchProbe(probeId, payload) {
        return window.VNG.apiJson(explicitProbePatchPath(probeId), {
            "method": "PATCH",
            "body": JSON.stringify(payload),
        });
    }

    function renderProbeUnreachableContext(probe) {
        const node = document.getElementById("sector-context");
        if (!node) {
            return;
        }
        const unreachable = probe && probe.status === "out_of_scut_range";
        node.hidden = !unreachable;
        node.textContent = unreachable
            ? translate(
                "probeOutOfScutRangeExplanation",
                "This probe is unreachable. It is too far away and outside the area covered by SCUT. Only its estimated coordinates are available."
            )
            : "";
    }

    function renderTerminalAlert(probe) {
        const node = document.getElementById("probe-terminal-alert");
        if (!node) {
            return;
        }

        const alert = probe && probe.alert ? probe.alert : null;
        if (!alert) {
            node.hidden = true;
            node.innerHTML = "";
            return;
        }

        const action = alert.action || {};
        const endpoint = action.endpoint || "";
        const method = action.method || "POST";
        const title = probe.status === "trapped_by_black_hole"
            ? translate("probeTerminalAlertBlackHoleTitle", alert.title || "No-return threshold crossed")
            : (probe.status === "dead"
                ? translate("probeTerminalAlertDeadTitle", alert.title || "Probe destroyed")
                : (alert.title || translate("probeTerminalAlertTitle", "Probe terminal state")));
        const message = probe.status === "trapped_by_black_hole"
            ? translate("probeTerminalAlertBlackHoleMessage", alert.message || probe.message || "")
            : (probe.status === "dead"
                ? translate("probeTerminalAlertDeadMessage", alert.message || probe.message || "")
                : (alert.message || probe.message || ""));
        node.hidden = false;
        node.innerHTML = "<div class=\"probe-terminal-alert-copy\">"
            + "<h3>" + window.VNG.escapeHtml(title) + "</h3>"
            + "<p>" + window.VNG.escapeHtml(message) + "</p>"
            + "</div>"
            + "<button class=\"probe-terminal-alert-action\" type=\"button\" data-endpoint=\"" + window.VNG.escapeHtml(endpoint) + "\" data-method=\"" + window.VNG.escapeHtml(method) + "\">"
            + window.VNG.escapeHtml(translate("reassignMindSnapshot", action.label || "Restore your mind into a new probe"))
            + "</button>";

        const button = node.querySelector(".probe-terminal-alert-action");
        button?.addEventListener("click", reassignMindSnapshot);
    }

    function renderProbeMetrics(data) {
        const probe = data && data.probe ? data.probe : {};
        currentProbeId = probe && probe.id ? String(probe.id) : currentProbeId;
        const nav = probe.navigation || {};
        const movement = probe.movement || null;
        const sector = probe.sector && probe.sector.relative ? probe.sector.relative : null;
        const observedAt = Date.now();
        const sensorDetail = probe.sensorMode === "degraded"
            ? window.VNG.escapeHtml(translate("sensorDegradedInfo", "At relativistic speeds, external sensors cannot analyze the environment in detail."))
            : (probe.sensorMode === "blind"
                ? window.VNG.escapeHtml(translate("sensorBlindInfo", "At this relativistic speed, external sensors are blinded."))
                : null);
        const sectorDetail = !sector && movement ? window.VNG.detailList([
            {"label": translate("originSector", "Origin sector"), "value": window.VNG.coordinate(movement.origin)},
            {"label": translate("destinationSector", "Arrival sector"), "value": window.VNG.coordinate(movement.target)},
            {"label": translate("remainingTime", "Remaining time"), "htmlValue": movementRemainingHtml(movement, observedAt)},
        ]) : null;

        renderTerminalAlert(probe);
        renderProbeIdentity(data);
        renderProbeUnreachableContext(probe);
        renderMovementCancelControl(probe);
        window.VNG.renderMetrics(document.getElementById("probe-summary"), [
            {
                "name": "status",
                "label": translate("status", "Status"),
                "value": probeStatusLabel(probe.status),
                "valueId": "probe-metric-status",
            },
            {
                "name": "integrity",
                "label": translate("integrity", "Integrity"),
                "value": probe.systems ? window.VNG.numberValue(probe.systems.integrityPercent, "%") : "-",
                "valueId": "probe-metric-integrity",
            },
            {
                "name": "sensors",
                "label": translate("sensors", "Sensors"),
                "value": sensorModeLabel(probe.sensorMode),
                "valueId": "probe-metric-sensors",
                "detail": sensorDetail,
            },
            {
                "name": "deuterium",
                "label": translate("deuterium", "Deuterium"),
                "value": probe.fuel ? window.VNG.numberValue(probe.fuel.deuterium, "%") : "-",
                "valueId": "probe-metric-deuterium",
            },
            {
                "name": "probe-improvements",
                "label": translate("installedProbeImprovements", "Installed upgrades"),
                "value": probeImprovementSummary(),
                "valueId": "probe-metric-improvements",
                "detail": probeImprovementDetail(),
            },
            {
                "name": "sector",
                "label": translate("sector", "Sector"),
                "value": sector ? window.VNG.coordinate(sector) : translate("transit", "Transit"),
                "valueId": "probe-metric-sector",
                "detail": sectorDetail,
            },
            {
                "name": "velocity",
                "label": translate("velocityC", "Velocity c"),
                "value": window.VNG.numberValue(nav.velocityC),
                "valueId": "probe-metric-velocity",
            },
            {
                "name": "heading",
                "label": translate("heading", "Heading"),
                "value": nav.direction ? window.VNG.coordinate(nav.direction) : "-",
                "valueId": "probe-metric-heading",
            },
        ]);
        renderDeuteriumMaxHint(probe);

        scheduleLiveMovementUpdates();
    }

    function newLogbookState(probeId) {
        return {
            probeId, page: null, etag: null, pages: [], start: 0, offset: 0, total: 0,
            mode: "", busy: false, available: false, loaded: false, notice: "", conflict: "",
        };
    }

    function currentLogbook(state) {
        const selected = window.VNG.selectedProbeId();
        return state === logbookState && (!selected || selected === state.probeId);
    }

    async function logbookAction(action) {
        const state = logbookState;
        if (!currentLogbook(state) || state.busy || !state.available) {
            return;
        }
        const focus = document.activeElement;
        state.busy = true;
        state.notice = "";
        renderLogbook();
        try {
            await action(state);
        } catch (error) {
            if (error.status === 412) {
                state.conflict = "Conflict";
            } else if (error.errorCode === "probe_not_in_same_sector") {
                state.available = false;
                state.blockReason = "NoContact";
            } else {
                state.notice = "Failed";
            }
        } finally {
            state.busy = false;
            if (currentLogbook(state)) {
                renderLogbook();
                if (document.activeElement === document.body && focus?.closest("#probe-logbook")) {
                    if (state.conflict) {
                        logbookNode("review").focus();
                    } else if (focus.closest("#probe-logbook-form") && !state.mode) {
                        logbookNode("edit").focus();
                    } else {
                        focus.focus();
                    }
                }
            }
        }
    }

    function acceptLogbookPage(state, response) {
        state.page = response.data.page;
        state.etag = response.headers.get("ETag");
        state.conflict = state.etag ? "" : "LoadingVersion";
        const summary = state.pages.find(item => item.id === state.page.id);
        if (summary) {
            summary.title = state.page.title;
            summary.public = state.page.public;
        }
    }

    // Another tab may have corrected the text even while this tab was withdrawing it.
    // Keep typed values, but compare future edits against the version returned with the new ETag.
    function reconcileLogbookDraft(state) {
        if (!currentLogbook(state) || state.mode !== "edit") {
            return;
        }
        const changes = logbookChanges();
        const form = logbookNode("form");
        for (const field of ["title", "content"]) {
            const input = form.elements[field];
            input.defaultValue = state.page[field].replace(/\r\n?/g, "\n");
            input.value = changes[field] ?? input.defaultValue;
        }
        state.comparing = true;
        state.notice = "Compare";
    }

    function fetchLogbookDetail(state, page) {
        return window.VNG.apiJsonWithHeaders(logbookPagePath(state, page), {method: "GET"});
    }

    // Only fetch the current block of titles. The initial selection is the latest page.
    async function loadLogbookPage(state, offset = null) {
        const size = 10;
        const list = start => window.VNG.apiJson(logbookApiPath(state, "/logbook-pages?limit=" + size + "&offset=" + start));
        let start = Math.floor((offset ?? 0) / size) * size;
        let result = await list(start);
        if (!currentLogbook(state) || !state.available) {
            return;
        }
        const last = Math.max(0, result.pagination.total - 1);
        offset = Math.min(offset ?? last, last);
        if (offset < start || offset >= start + size) {
            start = Math.floor(offset / size) * size;
            result = await list(start);
        }
        const summary = result.pages[offset - start];
        const detail = summary ? await fetchLogbookDetail(state, summary) : null;
        if (!currentLogbook(state) || !state.available) {
            return;
        }
        state.pages = result.pages;
        if (detail) {
            acceptLogbookPage(state, detail);
        } else {
            state.page = null;
            state.conflict = "";
        }
        state.loaded = true;
        state.start = start;
        state.total = result.pagination.total;
        state.offset = offset;
    }

    function ensureLogbookLoadedForCurrentProbe(probe, refresh) {
        const changed = logbookState.probeId !== currentProbeId;
        if (changed) {
            logbookNode("dialog").close("cancel");
            logbookState = newLogbookState(currentProbeId);
            setLogbookForm("");
        }
        const state = logbookState;
        const summary = probeSummary(state.probeId);
        if (!state.busy && (changed || refresh || state.suspend === undefined)) {
            state.suspend = summary?.suspendLogbookSharingOnContactLoss;
        }
        state.sector = window.VNG.coordinate(probe.sector?.relative || probe.movement?.origin);
        const lost = probe.status === "out_of_scut_range";
        state.available = Boolean(state.probeId) && !lost && !["dead", "trapped_by_black_hole"].includes(probe.status);
        state.blockReason = state.available ? "" : lost ? "NoContact" : "Unavailable";
        if (!state.available) {
            logbookNode("dialog").close("cancel");
            if (!state.mode) {
                state.page = null;
                state.pages = [];
                state.loaded = false;
            }
        }
        if (state.available && !state.mode && (!state.loaded || refresh)) {
            logbookAction(s => loadLogbookPage(s, s.loaded ? s.offset : null));
        } else {
            renderLogbook();
        }
    }

    async function submitLogbookForm(event) {
        event.preventDefault();
        const form = event.currentTarget;
        const changes = logbookChanges();
        if (!logbookState.mode || logbookState.conflict || !Object.keys(changes).length) {
            return;
        }
        await logbookAction(async state => {
            const editing = state.mode === "edit";
            const endpoint = editing ? logbookPagePath(state, state.page) : logbookApiPath(state, "/logbook-page");
            form.elements.title.readOnly = form.elements.content.readOnly = true;
            try {
                const response = await window.VNG.apiJsonWithHeaders(endpoint, {
                    method: editing ? "PATCH" : "POST",
                    headers: editing ? {"If-Match": state.etag} : {},
                    body: JSON.stringify(changes),
                });
                if (!currentLogbook(state) || !state.available) {
                    return;
                }
                acceptLogbookPage(state, response);
                setLogbookForm("");
                if (!editing) {
                    await loadLogbookPage(state);
                }
                state.notice = editing ? "Updated" : "Created";
            } finally {
                if (currentLogbook(state)) {
                    form.elements.title.readOnly = form.elements.content.readOnly = false;
                }
            }
        });
    }

    function confirmLogbookAction(publish) {
        const dialog = logbookNode("dialog");
        logbookNode("question").textContent = logbookText(publish ? "PublishQuestion" : "DisableQuestion");
        logbookNode("warning").textContent = publish
            ? logbookText("PublishAudience") + "\n\n" + logbookText("PublishChanges")
            : logbookText("DisableWarning");
        logbookNode("confirm").textContent = logbookText(publish ? "Publish" : "Disable");
        dialog.returnValue = "cancel";
        return new Promise(resolve => {
            dialog.addEventListener("close", () => resolve(dialog.returnValue === "confirm"), {once: true});
            dialog.showModal();
        });
    }

    async function changeLogbookVisibility(state) {
        const page = state.page;
        const publish = !page.public;
        if (publish && (state.conflict || (state.mode && Object.keys(logbookChanges()).length))) {
            return;
        }
        if (publish && !await confirmLogbookAction(true)) {
            return;
        }
        if (!currentLogbook(state) || !state.available) {
            return;
        }
        const response = await window.VNG.apiJsonWithHeaders(logbookPagePath(state, page), {
            method: "PATCH",
            headers: publish ? {"If-Match": state.etag} : {},
            body: JSON.stringify({public: publish}),
        });
        if (!currentLogbook(state) || !state.available) {
            return;
        }
        acceptLogbookPage(state, response);
        state.notice = publish ? "Published" : "Withdrawn";
        if (page.title !== state.page.title || page.content !== state.page.content) {
            reconcileLogbookDraft(state);
        }
    }

    async function changeLogbookSuspension(state) {
        const enabled = !state.suspend;
        if (!enabled && !await confirmLogbookAction(false)) {
            return;
        }
        if (!currentLogbook(state) || !state.available) {
            return;
        }
        const data = await patchProbe(state.probeId, {suspendLogbookSharingOnContactLoss: enabled});
        if (!currentLogbook(state)) {
            return;
        }
        probeList = data;
        state.suspend = probeSummary(state.probeId).suspendLogbookSharingOnContactLoss;
        state.notice = "SettingSaved";
        await window.VNG.refreshProbeSelector(data);
    }

    async function deleteCurrentLogbookPage(state) {
        if (!window.confirm(logbookText("DeleteConfirm"))) {
            return;
        }
        await window.VNG.apiJson(logbookPagePath(state, state.page), {method: "DELETE"});
        state.page = null;
        await loadLogbookPage(state, state.offset);
        state.notice = "Deleted";
    }

    function renderProbeError(error) {
        renderMovementCancelControl(null);
        renderTerminalAlert(null);
        renderProbeIdentity(null);
        renderProbeUnreachableContext(null);
        window.VNG.renderMetrics(document.getElementById("probe-summary"), [
            {
                "name": "status",
                "label": translate("status", "Status"),
                "value": error && error.message ? error.message : translate("requestDenied", "Request denied"),
                "valueId": "probe-metric-status",
            },
            {
                "name": "integrity",
                "label": translate("integrity", "Integrity"),
                "value": "-",
                "valueId": "probe-metric-integrity",
            },
            {
                "name": "sensors",
                "label": translate("sensors", "Sensors"),
                "value": "-",
                "valueId": "probe-metric-sensors",
            },
            {
                "name": "deuterium",
                "label": translate("deuterium", "Deuterium"),
                "value": "-",
                "valueId": "probe-metric-deuterium",
            },
            {
                "name": "probe-improvements",
                "label": translate("installedProbeImprovements", "Installed upgrades"),
                "value": "-",
                "valueId": "probe-metric-improvements",
            },
            {
                "name": "sector",
                "label": translate("sector", "Sector"),
                "value": "-",
                "valueId": "probe-metric-sector",
            },
            {
                "name": "velocity",
                "label": translate("velocityC", "Velocity c"),
                "value": "-",
                "valueId": "probe-metric-velocity",
            },
            {
                "name": "heading",
                "label": translate("heading", "Heading"),
                "value": "-",
                "valueId": "probe-metric-heading",
            },
        ]);
    }

    async function reassignMindSnapshot(event) {
        const button = event.currentTarget;
        const endpoint = button.dataset.endpoint || "/api/probe/mind-snapshot/reassign";
        const method = button.dataset.method || "POST";
        button.disabled = true;
        button.textContent = translate("mindSnapshotReassigning", "Reassigning...");

        try {
            await window.VNG.apiJson(endpoint, {
                "method": method,
                "body": JSON.stringify({}),
            });
            button.textContent = translate("mindSnapshotReassigned", "Snapshot reassigned");
            await loadProbe();
        } catch (error) {
            button.disabled = false;
            button.textContent = error && error.message ? error.message : translate("requestDenied", "Request denied");
        }
    }

    async function loadProbe(refresh = false) {
        if (loadInProgress) {
            return;
        }

        const selected = window.VNG.selectedProbeId();
        if (refresh) {
            window.VNG.resetProbeListCache();
            window.VNG.refreshNavigationSector();
        }
        loadInProgress = true;
        clearRefreshTimer();
        clearMovementTimer();

        try {
            const [data, listed] = await Promise.all([
                window.VNG.apiJson(window.VNG.probeApiPath(""), {"method": "GET"}),
                window.VNG.loadProbeList ? window.VNG.loadProbeList() : Promise.resolve(null),
            ]);
            if (selected !== window.VNG.selectedProbeId()) {
                scheduleRefresh(MIN_REFRESH_MS);
                return;
            }
            probeList = listed;
            renderProbeMetrics(data);
            ensureLogbookLoadedForCurrentProbe(data.probe, refresh);
            scheduleRefresh(window.VNG.nextRefreshDelay(data, DEFAULT_REFRESH_MS, MIN_REFRESH_MS, REFRESH_CUSHION_MS));
        } catch (error) {
            renderProbeError(error);
            scheduleRefresh(DEFAULT_REFRESH_MS);
        } finally {
            loadInProgress = false;
        }
    }

    function bindRefreshButton() {
        document.querySelector("[data-refresh=\"probe\"]")?.addEventListener("click", () => {
            loadProbe(true);
        });
    }

    function bindMovementCancellation() {
        document.getElementById("probe-movement-cancel")?.addEventListener("click", cancelMovement);
    }

    function bindLogbook() {
        logbookNode("prev").addEventListener("click", () => logbookAction(s => loadLogbookPage(s, s.offset - 1)));
        logbookNode("next").addEventListener("click", () => logbookAction(s => loadLogbookPage(s, s.offset + 1)));
        logbookNode("list").addEventListener("change", event => {
            const offset = Number(event.target.value);
            logbookAction(s => loadLogbookPage(s, offset));
        });
        for (const [button, mode] of [["add", "create"], ["edit", "edit"], ["cancel", ""]]) {
            logbookNode(button).addEventListener("click", () => {
                const previous = logbookState.mode;
                setLogbookForm(mode);
                logbookState.notice = "";
                renderLogbook();
                if (!mode) {
                    logbookNode(previous === "edit" ? "edit" : "add").focus();
                }
            });
        }
        logbookNode("delete").addEventListener("click", () => logbookAction(deleteCurrentLogbookPage));
        logbookNode("form").addEventListener("submit", submitLogbookForm);
        logbookNode("form").addEventListener("input", renderLogbookSharing);
        logbookNode("suspend").addEventListener("change", () => logbookAction(changeLogbookSuspension));
        logbookNode("share").addEventListener("click", () => logbookAction(changeLogbookVisibility));
        logbookNode("review").addEventListener("click", () => logbookAction(async state => {
            const response = await fetchLogbookDetail(state, state.page);
            if (!currentLogbook(state) || !state.available) {
                return;
            }
            acceptLogbookPage(state, response);
            reconcileLogbookDraft(state);
        }));
    }

    function bindProbeIdentity() {
        const container = document.getElementById("probe-identity");
        if (!container || container.dataset.probeIdentityBound === "1") {
            return;
        }
        container.dataset.probeIdentityBound = "1";

        container.addEventListener("click", (event) => {
            const settingsButton = event.target.closest(".probe-settings-button");
            if (settingsButton) {
                const form = container.querySelector(".probe-rename-form");
                if (!form) {
                    return;
                }
                const willOpen = form.hidden;
                form.hidden = !willOpen;
                settingsButton.setAttribute("aria-expanded", willOpen ? "true" : "false");
                if (willOpen) {
                    form.querySelector("input[name=\"name\"]")?.focus();
                }
                return;
            }

            const accordionButton = event.target.closest(".probe-instance-accordion-trigger");
            if (accordionButton) {
                const targetId = accordionButton.getAttribute("aria-controls") || "";
                const panel = targetId ? document.getElementById(targetId) : null;
                const willOpen = accordionButton.getAttribute("aria-expanded") !== "true";
                accordionButton.setAttribute("aria-expanded", willOpen ? "true" : "false");
                if (panel) {
                    panel.hidden = !willOpen;
                }
            }
        });

        container.addEventListener("change", (event) => {
            if (!event.target.matches(".probe-instance-form select[name=\"probeId\"]")) {
                return;
            }
            const form = event.target.closest(".probe-instance-form");
            const submit = form ? form.querySelector("button[type=\"submit\"]") : null;
            if (submit) {
                submit.disabled = !event.target.value;
            }
        });

        container.addEventListener("submit", async (event) => {
            const renameForm = event.target.closest(".probe-rename-form");
            const instanceForm = event.target.closest(".probe-instance-form");
            if (!renameForm && !instanceForm) {
                return;
            }

            event.preventDefault();
            const form = renameForm || instanceForm;
            const submit = form.querySelector("button[type=\"submit\"]");
            if (submit) {
                submit.disabled = true;
            }

            try {
                let response;
                if (renameForm) {
                    response = await patchProbe(renameForm.dataset.probeId, {
                        "name": renameForm.querySelector("input[name=\"name\"]")?.value || "",
                    });
                    probeNotice = {"type": "success", "text": translate("probeRenamed", "Probe renamed.")};
                } else {
                    const targetProbeId = instanceForm.querySelector("select[name=\"probeId\"]")?.value || "";
                    if (!targetProbeId) {
                        return;
                    }
                    response = await patchProbe(targetProbeId, {"isDefault": true});
                    probeNotice = {
                        "type": "success",
                        "text": translate("probeInstanceSwitchSuccess", "Votre instance cognitive a été transférée vers la sonde sélectionnée. L’ancienne sonde passe en mode drone."),
                    };
                }

                probeList = await (window.VNG.refreshProbeSelector ? window.VNG.refreshProbeSelector(response) : Promise.resolve(response));
                await loadProbe();
            } catch (error) {
                probeNotice = {"type": "error", "text": error && error.message ? error.message : translate("requestDenied", "Request denied")};
                await loadProbe();
            } finally {
                if (submit) {
                    submit.disabled = false;
                }
            }
        });
    }

    document.addEventListener("DOMContentLoaded", () => {
        if (document.body.dataset.authenticated !== "1" || !document.getElementById("probe-summary")) {
            return;
        }

        withVng(async () => {
            i18n = await window.VNG.loadI18n();
            await loadProbeImprovementsOnce();
            bindRefreshButton();
            bindMovementCancellation();
            bindProbeIdentity();
            bindLogbook();
            renderLogbook();
            loadProbe();
        });
    });
}());
