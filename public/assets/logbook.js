document.addEventListener("DOMContentLoaded", async () => {
    const node = key => document.getElementById("logbook-" + key);
    const panel = node("reader");
    const {author, reader} = panel.dataset;
    const initial = JSON.parse(panel.dataset.initial);
    delete panel.dataset.initial;
    const messages = await window.VNG.loadI18n();
    const dates = new Intl.DateTimeFormat(document.documentElement.lang, {dateStyle: "medium", timeStyle: "short"});
    const get = (path, params = {}) => {
        const query = new URLSearchParams({readerProbeId: reader, ...params});
        return window.VNG.apiJson("/api/probe/" + author + path + "?" + query, {cache: "no-store"});
    };

    let generation = 0;
    let block = null;
    let current = 0;

    function clear() {
        block = null;
        node("layout").hidden = true;
        node("detail").hidden = true;
        node("pages").replaceChildren();
        for (const key of ["author", "title", "text", "position", "range", "created", "updated"]) {
            node(key).textContent = "";
            node(key).removeAttribute("datetime");
        }
    }

    function status(message) {
        node("status").textContent = message;
        node("status").hidden = !message;
    }

    function fail(code) {
        clear();
        status([400, 401, 403, 404, 422].includes(code) ? messages.logbookDenied : messages.logbookReadFailed);
    }

    function renderIndex() {
        const {pages, pagination: {offset, total, hasMore}} = block;
        node("pages").replaceChildren(...pages.map((page, i) => {
            const item = document.createElement("li");
            const button = document.createElement("button");
            button.type = "button";
            button.textContent = (offset + i + 1) + " · " + page.title;
            if (offset + i === current) {
                button.setAttribute("aria-current", "page");
            }
            button.addEventListener("click", () => openPage(offset + i));
            item.append(button);
            return item;
        }));
        node("range").textContent = (offset + 1) + "–" + (offset + pages.length) + " / " + total;
        node("earlier").disabled = offset === 0;
        node("later").disabled = !hasMore;
        node("layout").hidden = false;
    }

    function renderPage(page) {
        node("title").textContent = page.title;
        node("text").textContent = page.content;
        for (const key of ["created", "updated"]) {
            const timestamp = page[key + "At"];
            node(key).dateTime = timestamp;
            node(key).textContent = dates.format(new Date(timestamp));
        }
        node("position").textContent = (current + 1) + " / " + block.pagination.total;
        node("prev").disabled = current === 0;
        node("next").disabled = current + 1 >= block.pagination.total;
        node("detail").hidden = false;
    }

    async function openPage(index, focus = true, reload = false) {
        const request = ++generation;
        status(messages.logbookLoading);
        try {
            let list = block;
            const limit = list.pagination.limit;
            const offset = Math.floor(index / limit) * limit;
            if (reload || offset !== list.pagination.offset) {
                list = await get("/logbook-pages", {limit, offset});
                if (request !== generation) return;
            }
            if (!list.pagination.total) {
                clear();
                node("author").textContent = initial.name;
                status(messages.logbookNoPublicPages);
                return;
            }
            const entry = list.pages[index - offset];
            if (!entry || entry.public !== true) {
                fail(404);
                return;
            }
            const {page} = await get("/logbook-page/" + entry.id);
            if (request !== generation) return;
            if (!page.public || page.id !== entry.id || String(page.probeId) !== author) {
                fail(404);
                return;
            }
            // A withdrawal elsewhere can change the public rank between requests.
            if (page.sortOrder !== index + 1) {
                if (!reload) return openPage(page.sortOrder - 1, focus, true);
                fail(404);
                return;
            }
            entry.title = page.title;
            block = list;
            current = index;
            status("");
            renderIndex();
            renderPage(page);
            if (focus) node("title").focus();
        } catch (error) {
            if (request === generation) fail(error.status);
        }
    }

    node("prev").addEventListener("click", () => openPage(current - 1));
    node("next").addEventListener("click", () => openPage(current + 1));
    node("earlier").addEventListener("click", () => openPage(block.pagination.offset - block.pagination.limit));
    node("later").addEventListener("click", () => openPage(block.pagination.offset + block.pagination.limit));
    node("to-index").addEventListener("click", () => {
        node("pages").querySelector('[aria-current="page"]').focus();
    });
    node("refresh").addEventListener("click", () => {
        if (block) openPage(current, true, true);
        else window.location.reload();
    });
    window.addEventListener("pagehide", () => {
        ++generation;
        clear();
    });
    window.addEventListener("pageshow", event => {
        if (event.persisted) window.location.reload();
    });

    if (initial.status !== 200) {
        fail(initial.status);
        return;
    }
    node("author").textContent = initial.name;
    block = initial.list;
    delete initial.list;
    await openPage(0, false);
});
