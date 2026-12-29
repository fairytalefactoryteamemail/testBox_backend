"use strict";

(() => {
    const dialog = document.getElementById("image-lightbox");
    const image = document.getElementById("image-lightbox-image");
    const caption = document.getElementById("image-lightbox-caption");
    const closeButton = dialog?.querySelector(".image-lightbox-close");

    if (
        !dialog ||
        !image ||
        !caption ||
        !closeButton ||
        typeof dialog.showModal !== "function"
    ) {
        return;
    }

    let trigger = null;

    const links = document.querySelectorAll(
        ".setup-guide .setup-image-link"
    );

    links.forEach((link) => {
        link.removeAttribute("target");
        link.setAttribute("aria-haspopup", "dialog");
        link.setAttribute("aria-controls", "image-lightbox");

        const thumbnail = link.querySelector("img");
        const description = thumbnail?.alt || "تصویر راهنما";

        link.setAttribute(
            "aria-label",
            `بزرگ‌نمایی ${description}`
        );

        link.addEventListener("click", (event) => {
            if (
                event.ctrlKey ||
                event.metaKey ||
                event.shiftKey ||
                event.altKey
            ) {
                return;
            }

            event.preventDefault();

            if (dialog.open) {
                return;
            }

            trigger = link;

            image.alt = description;
            caption.textContent = description;
            image.src = link.href;

            dialog.showModal();
            dialog.scrollTop = 0;

            document.documentElement.classList.add(
                "image-lightbox-open"
            );
        });
    });

    closeButton.addEventListener("click", () => {
        dialog.close();
    });

    let pointerStartedOutside = false;

    const isOutside = (event) => {
        const rect = dialog.getBoundingClientRect();

        return (
            event.clientX < rect.left ||
            event.clientX > rect.right ||
            event.clientY < rect.top ||
            event.clientY > rect.bottom
        );
    };

    dialog.addEventListener("pointerdown", (event) => {
        pointerStartedOutside = isOutside(event);
    });

    dialog.addEventListener("click", (event) => {
        if (pointerStartedOutside && isOutside(event)) {
            dialog.close();
        }

        pointerStartedOutside = false;
    });

    dialog.addEventListener("close", () => {
        document.documentElement.classList.remove(
            "image-lightbox-open"
        );

        image.removeAttribute("src");
        image.alt = "";
        caption.textContent = "";

        trigger?.focus({ preventScroll: true });
        trigger = null;
    });
})();