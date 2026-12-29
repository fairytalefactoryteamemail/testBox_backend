"use strict";

(() => {
    const search = document.getElementById("cli-search");
    const list = document.getElementById("cli-command-list");
    const status = document.getElementById("cli-search-status");
    const noResults = document.getElementById("cli-no-results");

    if (!search || !list || !status || !noResults) {
        return;
    }

    const categories = [...list.querySelectorAll(".cli-category")];
    const commands = [...list.querySelectorAll(".cli-command")];

    const normalize = (value) => {
        return value
            .normalize("NFKC")
            .toLowerCase()
            .replace(/ي/g, "ی")
            .replace(/ك/g, "ک")
            .replace(/\u200c/g, " ")
            .replace(/\s+/g, " ")
            .trim();
    };

    const searchTexts = new Map(
        commands.map((command) => [
            command,
            normalize(command.textContent)
        ])
    );

    let savedOpenStates = null;

    const filterCommands = () => {
        const query = normalize(search.value);
        const terms = query.split(" ").filter(Boolean);

        if (query && savedOpenStates === null) {
            savedOpenStates = new Map(
                commands.map((command) => [command, command.open])
            );
        }

        let visibleCount = 0;

        commands.forEach((command) => {
            const text = searchTexts.get(command);
            const matches = terms.every((term) => text.includes(term));

            command.hidden = !matches;

            if (matches) {
                visibleCount += 1;
            }

            if (query) {
                command.open = matches;
            } else if (savedOpenStates) {
                command.open = savedOpenStates.get(command);
            }
        });

        categories.forEach((category) => {
            const hasVisibleCommands = [
                ...category.querySelectorAll(".cli-command")
            ].some((command) => !command.hidden);

            category.hidden = !hasVisibleCommands;
        });

        noResults.hidden = visibleCount > 0;

        status.textContent = query
            ? `${visibleCount.toLocaleString("fa-IR")} مورد پیدا شد.`
            : "";

        if (!query) {
            savedOpenStates = null;
        }
    };

    search.addEventListener("input", filterCommands);

    const openLinkedCommand = () => {
        const id = window.location.hash.slice(1);
        const target = document.getElementById(id);

        if (!target || !target.matches(".cli-command")) {
            return;
        }

        if (search.value) {
            search.value = "";
            filterCommands();
        }

        target.open = true;
        target.scrollIntoView({ block: "start" });
    };

    window.addEventListener("hashchange", openLinkedCommand);

    filterCommands();
    openLinkedCommand();
})();