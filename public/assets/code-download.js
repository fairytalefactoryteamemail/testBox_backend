"use strict";

document.querySelectorAll("[data-code-example]").forEach((example) => {
    const tabs = Array.from(example.querySelectorAll(".code-tab"));
    const panels = Array.from(example.querySelectorAll(".code-variant"));
    const tabList = example.querySelector(".code-tabs");
    const downloadButton = example.querySelector(".code-download");
const copyButton = example.querySelector(".code-copy");
const copyLabel = example.querySelector(".code-copy-label");
const actionStatus = example.querySelector(".code-action-status");

let copyFeedbackTimer;

if (copyButton) {
    copyButton.hidden = false;

    copyButton.addEventListener("click", async () => {
        const activePanel = panels.find((panel) => !panel.hidden);
        const code = activePanel?.querySelector("code");

        if (!code) return;

        window.clearTimeout(copyFeedbackTimer);

        if (actionStatus) {
            actionStatus.textContent = "";
        }

        try {
            if (!navigator.clipboard?.writeText) {
                throw new Error("Clipboard API is unavailable.");
            }

            await navigator.clipboard.writeText(code.textContent);

            if (copyLabel) {
                copyLabel.textContent = "کپی شد";
            }

            if (actionStatus) {
                actionStatus.textContent = "کد کپی شد.";
            }
        } catch {
            if (copyLabel) {
                copyLabel.textContent = "کپی";
            }

            if (actionStatus) {
                actionStatus.textContent =
                    "کپی انجام نشد؛ کد را انتخاب و دستی کپی کنید.";
            }
        }

        copyFeedbackTimer = window.setTimeout(() => {
            if (copyLabel) {
                copyLabel.textContent = "کپی";
            }

            if (actionStatus) {
                actionStatus.textContent = "";
            }
        }, 3000);
    });
}
    function activateTab(selectedTab, moveFocus = false) {
        const selectedPanelId = selectedTab.getAttribute("aria-controls");

        tabs.forEach((tab) => {
            const selected = tab === selectedTab;

            tab.setAttribute("aria-selected", String(selected));
            tab.tabIndex = selected ? 0 : -1;
        });

        panels.forEach((panel) => {
            panel.hidden = panel.id !== selectedPanelId;
        });

        if (moveFocus) {
            selectedTab.focus();
        }
    }

    if (tabs.length > 0) {
        activateTab(tabs[0]);

        if (tabList) {
            tabList.hidden = false;
        }

        tabs.forEach((tab, index) => {
            tab.addEventListener("click", () => {
                activateTab(tab);
            });

            tab.addEventListener("keydown", (event) => {
                let nextIndex;

                switch (event.key) {
                    case "ArrowRight":
                        nextIndex = (index + 1) % tabs.length;
                        break;

                    case "ArrowLeft":
                        nextIndex = (index - 1 + tabs.length) % tabs.length;
                        break;

                    case "Home":
                        nextIndex = 0;
                        break;

                    case "End":
                        nextIndex = tabs.length - 1;
                        break;

                    default:
                        return;
                }

                event.preventDefault();
                activateTab(tabs[nextIndex], true);
            });
        });
    }

    if (!downloadButton) {
        return;
    }

    downloadButton.hidden = false;

    downloadButton.addEventListener("click", () => {
        const activePanel = panels.find((panel) => !panel.hidden);
        const code = activePanel?.querySelector("code");

        if (!activePanel || !code) {
            return;
        }

        const filename = activePanel.dataset.filename || "example.txt";

        const blob = new Blob(
            [code.textContent],
            { type: "text/plain;charset=utf-8" }
        );

        const url = URL.createObjectURL(blob);
        const link = document.createElement("a");

        link.href = url;
        link.download = filename;
        link.hidden = true;

        document.body.appendChild(link);
        link.click();
        link.remove();

        window.setTimeout(() => {
            URL.revokeObjectURL(url);
        }, 10000);
    });
});