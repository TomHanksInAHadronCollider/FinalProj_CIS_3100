/* Smart Asset dashboard: jQuery + Bootstrap 5. */
$(function () {
    "use strict";

    const SERVICES = window.SERVICES || {};
    const STATUS_BADGE = {
        UPLOADING: "text-bg-info", PENDING: "text-bg-info", PROCESSING: "text-bg-warning",
        COMPLETED: "text-bg-success", FAILED: "text-bg-danger", REJECTED: "text-bg-danger"
    };
    const detailModal = new bootstrap.Modal(document.getElementById("assetDetailModal"));
    let isSearchActive = false;   // pause polling while search results are shown
    let openAssetId = null;

    // ---------- helpers ----------
    const esc = (v) => $("<div>").text(v == null ? "" : String(v)).html();
    const badge = (s) => `<span class="badge status-${esc(s)} ${STATUS_BADGE[s] || "text-bg-secondary"}">${esc(s)}</span>`;
    const size = (n) => n == null ? "" : n < 1024 ? `${n} B` : n < 1048576 ? `${Math.round(n / 1024)} KB` : `${(n / 1048576).toFixed(1)} MB`;
    const serviceName = (id) => (SERVICES[id] && SERVICES[id].name) || id;
    const ago = (iso) => {
        const s = Math.max(0, (Date.now() - new Date(iso)) / 1000);
        if (s < 60) return `${Math.floor(s)}s ago`;
        if (s < 3600) return `${Math.floor(s / 60)}m ago`;
        if (s < 86400) return `${Math.floor(s / 3600)}h ago`;
        return new Date(iso).toLocaleDateString();
    };
    const errorText = (xhr) => (xhr.responseJSON && xhr.responseJSON.error) || `Request failed (${xhr.status})`;

    function toast(message, ok = true) {
        const $t = $(`<div class="toast align-items-center border-0 ${ok ? "text-bg-dark" : "text-bg-danger"}" role="status" aria-live="polite">
            <div class="d-flex"><div class="toast-body"></div>
            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button></div></div>`);
        $t.find(".toast-body").text(message);
        $("#toasts").append($t);
        const t = new bootstrap.Toast($t[0], { delay: 4500 });
        $t.on("hidden.bs.toast", () => $t.remove());
        t.show();
    }

    // ---------- table ----------
    function renderRows(assets, isSearch) {
        if (!assets.length) {
            $("#assetTableBody").html(`<tr><td colspan="4" class="text-center text-secondary py-4">${
                isSearch ? "No matches. Only completed assets are searchable." : "No assets yet. Upload something to get started."}</td></tr>`);
            return;
        }
        $("#assetTableBody").html(assets.map((a) => {
            const match = a.similarity != null ? ` · <span class="text-success fw-semibold text-nowrap">${(a.similarity * 100).toFixed(1)}% match</span>` : "";
            const tags = (a.tags || []).slice(0, 8).map((t) => `<span class="tag-pill">${esc(t)}</span>`).join(" ");
            return `<tr data-id="${esc(a.id)}">
                <td>
                    <div class="asset-name">${esc(a.title || a.filename)}</div>
                    <div class="small text-secondary">${esc(a.filename)} · ${esc(a.kind || "?")} · ${size(a.size_bytes)}${match}</div>
                    ${tags ? `<div class="mt-1 d-flex flex-wrap gap-1">${tags}</div>` : ""}
                    ${a.status === "COMPLETED" && a.summary ? `<div class="small mt-1 text-body-secondary">${esc(a.summary.slice(0, 160))}${a.summary.length > 160 ? "…" : ""}</div>` : ""}
                    ${a.error ? `<div class="small text-danger mt-1">${esc(a.error)}</div>` : ""}
                </td>
                <td class="small text-secondary">${esc(serviceName(a.service))}</td>
                <td>${badge(a.status)}${a.attempts > 1 ? `<div class="small text-secondary">attempt ${a.attempts}</div>` : ""}</td>
                <td class="small text-secondary text-nowrap">${ago(a.created_at)}</td>
            </tr>`;
        }).join(""));
    }

    function loadAssets() {
        const status = $("#statusFilter").val();
        $.getJSON("status.php", status ? { status } : {})
            .done((data) => {
                $("[data-count]").each(function () { $(this).text(data.counts[$(this).data("count")] || 0); });
                $("#modeLabel").text(`ENV_MODE=${data.mode} · AI=${data.ai}`);
                if (!isSearchActive) renderRows(data.assets, false);
            })
            .fail((xhr) => {
                if (!isSearchActive) $("#assetTableBody").html(`<tr><td colspan="4" class="text-center text-danger py-4">${esc(errorText(xhr))}</td></tr>`);
            });
    }

    // ---------- upload ----------
    function uploadFiles(files) {
        const service = $("#serviceSelect").val();
        $.each(files, (_, file) => {
            const fd = new FormData();
            fd.append("asset", file);
            fd.append("service", service);
            $.ajax({ url: "upload.php", type: "POST", data: fd, processData: false, contentType: false })
                .done(() => { toast(`Queued ${file.name}. Processing in the background…`); resetSearch(); })
                .fail((xhr) => toast(`${file.name}: ${errorText(xhr)}`, false))
                .always(loadAssets);
        });
    }

    const $drop = $("#dropZone");
    $drop.on("click", () => $("#assetInput").trigger("click"));
    $drop.on("keydown", (e) => { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); $("#assetInput").trigger("click"); } });
    $drop.on("dragenter dragover", (e) => { e.preventDefault(); $drop.addClass("over"); });
    $drop.on("dragleave drop", (e) => { e.preventDefault(); $drop.removeClass("over"); });
    $drop.on("drop", (e) => uploadFiles(e.originalEvent.dataTransfer.files));
    $("#assetInput").on("change", function () { uploadFiles(this.files); $(this).val(""); });

    const showHint = () => $("#serviceHint").text($("#serviceSelect option:selected").data("tagline") || "");
    $("#serviceSelect").on("change", showHint);
    showHint();

    // ---------- search ----------
    function runSearch(formData, label) {
        $.ajax({ url: "search.php", type: "POST", data: formData, processData: false, contentType: false })
            .done((data) => {
                isSearchActive = true;
                $("#libraryTitle").text(label);
                $("#resetSearchBtn").removeClass("d-none");
                renderRows(data.results, true);
            })
            .fail((xhr) => toast(errorText(xhr), false));
    }

    $("#searchForm").on("submit", function (e) {
        e.preventDefault();
        const q = $.trim($("#searchQuery").val());
        if (!q) return resetSearch();
        const fd = new FormData();
        fd.append("q", q);
        fd.append("mode", $("input[name=mode]:checked").val());
        runSearch(fd, `Results for “${q}”`);
    });

    $("#searchImage").on("change", function () {
        if (!this.files.length) return;
        const fd = new FormData();
        fd.append("query_image", this.files[0]);
        runSearch(fd, `Assets similar to ${this.files[0].name}`);
    });

    function resetSearch() {
        isSearchActive = false;
        $("#searchForm")[0].reset();
        $("#resetSearchBtn").addClass("d-none");
        $("#libraryTitle").text("Asset library");
        loadAssets();
    }
    $("#resetSearchBtn").on("click", resetSearch);
    $("#statusFilter").on("change", loadAssets);

    // ---------- detail modal ----------
    function field(label, value) {
        if (value == null || value === "" || (Array.isArray(value) && !value.length)) return "";
        const text = Array.isArray(value)
            ? value.map((x) => (typeof x === "object" ? JSON.stringify(x) : x)).join(", ")
            : typeof value === "object" ? JSON.stringify(value) : value;
        return `<dt>${esc(label)}</dt><dd>${esc(text)}</dd>`;
    }

    function renderIssues(issues) {
        const color = { HIGH: "danger", MEDIUM: "warning", LOW: "secondary" };
        return `<table class="table table-sm small"><thead><tr><th>Severity</th><th>Issue</th><th>Recommendation</th></tr></thead><tbody>${
            issues.map((i) => `<tr><td><span class="badge text-bg-${color[i.severity] || "secondary"}">${esc(i.severity)}</span></td>
                <td>${esc(i.item)}<div class="text-secondary">${esc(i.category)}</div></td><td>${esc(i.recommendation)}</td></tr>`).join("")
        }</tbody></table>`;
    }

    function openAsset(id) {
        $.getJSON("asset.php", { id }).done((a) => {
            openAssetId = id;
            const r = a.extracted_metadata || {};
            const content = `content.php?id=${encodeURIComponent(id)}`;
            $("#modalTitle").text(a.title || a.filename);
            $("#modalStatus").html(badge(a.status));
            $("#modalRetry").toggleClass("d-none", a.status !== "FAILED");
            $("#modalPreview").html(
                a.status === "REJECTED" ? "" :
                a.kind === "image" ? `<img src="${content}" alt="${esc(r.alt_text || a.filename)}">` :
                a.kind === "audio" ? `<audio controls src="${content}"></audio>` :
                a.kind === "pdf" ? `<a class="btn btn-sm btn-outline-secondary" href="${content}" target="_blank" rel="noopener">Open PDF ↗</a>` : "");
            $("#modalMeta").html([
                field("File", a.filename), field("Service", serviceName(a.service)), field("Type", a.mime_type),
                field("Size", size(a.size_bytes)), field("Attempts", a.attempts), field("Model", a.model_version),
                field("Embeddings", [a.has_text_embedding && "text 768-d", a.has_multimodal_embedding && "multimodal 1408-d"].filter(Boolean)),
                field("Uploaded", new Date(a.created_at).toLocaleString()),
                field("Processed", a.processed_at && new Date(a.processed_at).toLocaleString()),
            ].join(""));

            if (a.status !== "COMPLETED") {
                $("#modalBody").html(a.error
                    ? `<div class="alert alert-danger">${esc(a.error)}</div>`
                    : `<div class="alert alert-info">This asset is still being processed. This window updates when it's ready.</div>`);
            } else {
                const skip = new Set(["title", "summary", "tags", "transcript", "issues"]);
                const extras = Object.entries(r).filter(([k]) => !skip.has(k));
                $("#modalBody").html(`
                    ${r.summary ? `<p>${esc(r.summary)}</p>` : ""}
                    ${(r.tags || []).length ? `<div class="d-flex flex-wrap gap-1 mb-3">${r.tags.map((t) => `<span class="badge text-bg-secondary">${esc(t)}</span>`).join("")}</div>` : ""}
                    ${Array.isArray(r.issues) && r.issues.length && typeof r.issues[0] === "object" ? renderIssues(r.issues) : field("issues", r.issues) ? `<dl class="small">${field("issues", r.issues)}</dl>` : ""}
                    <dl class="small">${extras.map(([k, v]) => field(k.replace(/_/g, " "), v)).join("")}</dl>
                    ${r.transcript ? `<h6>Transcript</h6><div class="transcript mb-3">${esc(r.transcript)}</div>` : ""}
                    <h6>Raw extracted metadata (JSONB)</h6>
                    <pre class="json-view">${esc(JSON.stringify(r, null, 2))}</pre>`);
            }
            detailModal.show();
        }).fail((xhr) => toast(errorText(xhr), false));
    }

    $("#assetTableBody").on("click", "tr[data-id]", function () { openAsset($(this).data("id")); });
    $("#assetDetailModal").on("hidden.bs.modal", () => { openAssetId = null; });

    $("#modalRetry").on("click", () => {
        $.post("retry.php", { id: openAssetId })
            .done(() => { toast("Re-queued for processing."); openAsset(openAssetId); loadAssets(); })
            .fail((xhr) => toast(errorText(xhr), false));
    });
    $("#modalDelete").on("click", () => {
        if (!confirm("Delete this asset and its file? This cannot be undone.")) return;
        $.post("delete.php", { id: openAssetId })
            .done(() => { detailModal.hide(); toast("Deleted."); loadAssets(); })
            .fail((xhr) => toast(errorText(xhr), false));
    });

    // ---------- polling ----------
    loadAssets();
    setInterval(() => {
        loadAssets();
        const status = $("#modalStatus").text();
        if (openAssetId && !["COMPLETED", "REJECTED", "FAILED"].includes(status)) openAsset(openAssetId);
    }, 3000);
});
