"use strict";

(() => {
    const searchBox = document.querySelector(".library-search");
    const input = document.getElementById("library-search-input");
    const status = document.getElementById("library-search-status");

    if (!searchBox || !input || !status) {
        return;
    }

    const normalize = (text) => {
        return text
            .normalize("NFKC")
            .toLowerCase()
            .replace(/[يى]/g, "ی")
            .replace(/ك/g, "ک")
            .replace(/[\u064B-\u065F\u0670\u0640]/g, "")
            .replace(/[\u200C\u200D]/g, "")
            .replace(/\s+/g, " ")
            .trim();
    };

    const links = new Map(
        Array.from(
            document.querySelectorAll(".library-toc a[href^='#']")
        ).map((link) => [
            link.getAttribute("href").slice(1),
            link
        ])
    );

    const topics = Array.from(
        document.querySelectorAll(".library-topic")
    ).map((section) => {
        const searchableText = Array.from(
            section.querySelectorAll(
                "h2, .eyebrow, .section-summary, " +
                ".library-signature, .library-aliases, " +
                ".library-note, pre code"
            )
        )
            .map((element) => element.textContent)
            .join(" ");

        return {
            section,
            link: links.get(section.id),
            text: normalize(searchableText)
        };
    });

    const numberFormat = new Intl.NumberFormat("fa-IR");

    function filterTopics() {
        const query = normalize(input.value);
        const words = query.split(" ").filter(Boolean);

        let matches = 0;

        for (const topic of topics) {
            const visible = words.every(
                (word) => topic.text.includes(word)
            );

            topic.section.hidden = !visible;

            if (topic.link) {
                topic.link.hidden = !visible;
            }

            if (visible) {
                matches++;
            }
        }

        if (!query) {
            status.textContent =
                `${numberFormat.format(topics.length)} بخش قابل جست‌وجو است.`;
        } else if (matches === 0) {
            status.textContent =
                "نتیجه‌ای پیدا نشد؛ نام دیگری را امتحان کن.";
        } else {
            status.textContent =
                `${numberFormat.format(matches)} بخش پیدا شد.`;
        }
    }

    input.addEventListener("input", filterTopics);

    searchBox.hidden = false;
    filterTopics();
})();