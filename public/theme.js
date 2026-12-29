(() => {
    const STORAGE_KEY = "testbox_theme";
    const THEMES = ["light", "dark"];

    function getSavedTheme() {
        const saved = localStorage.getItem(STORAGE_KEY);
        return THEMES.includes(saved) ? saved : "light";
    }

    function applyTheme(theme) {
        if (!THEMES.includes(theme)) return;

        document.documentElement.setAttribute("data-theme", theme);
        document.documentElement.classList.toggle("dark", theme === "dark");

        localStorage.setItem(STORAGE_KEY, theme);

        window.dispatchEvent(
            new CustomEvent("themechange", {
                detail: { theme }
            })
        );
    }

    function toggleTheme() {
        const current = document.documentElement.getAttribute("data-theme");
        applyTheme(current === "dark" ? "light" : "dark");
    }

    // اعمال پوسته هنگام بارگذاری
    applyTheme(getSavedTheme());

    // توابع قابل استفاده در صفحات
    window.TestBoxTheme = {
        set: applyTheme,
        toggle: toggleTheme,
        get: () => document.documentElement.getAttribute("data-theme")
    };

    // اتصال دکمه تغییر پوسته
    document.addEventListener("click", (event) => {
        const button = event.target.closest("[data-theme-toggle]");
        if (button) toggleTheme();
    });
})();