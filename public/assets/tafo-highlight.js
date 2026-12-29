"use strict";

(() => {
    const keywords = new Set([
        // English
        "var", "class", "func", "return", "this",
        "if", "else", "while", "for",
        "break", "continue", "step",
        "import", "as", "export", "public",

        // فارسی
        "متغیر", "کلاس", "تابع", "برگردان", "این",
        "اگر", "وگرنه", "تاوقتی", "برای",
        "بشکن", "ادامه", "گام",
        "واردکردن", "به‌عنوان", "صادر", "عمومی",

        // Русский
        "переменная", "пер", "класс", "функция", "функ",
        "возврат", "это", "если", "иначе", "пока",
        "для", "прервать", "продолжить", "шаг",
        "импорт", "как", "экспорт",

        // 日本語
        "変数", "類", "クラス", "機能", "関数",
        "返す", "自身", "もし", "それ以外", "の間",
        "のために", "中断", "続行", "ステップ",
        "インポート", "として", "エクスポート"
    ]);

    const types = new Set([
        "int", "float", "string", "bool",
        "sci_decimal", "SciDecimal", "list", "dict", "any",

        "عدد", "اعشار", "رشته", "بول",
        "عدد_علمی", "لیست", "دیکشنری",

        "цел", "вещ", "стр", "лог",
        "науч_дес", "список", "словарь",

        "整数", "浮動", "文字列", "論理",
        "科学小数", "リスト", "辞書"
    ]);

    const builtins = new Set([
        "print", "length",
        "چاپ", "طول",
        "печать", "длина",
        "表示", "長さ"
    ]);

    const literals = new Set([
        "true", "false",
        "درست", "نادرست",
        "истина", "ложь",
        "真", "偽"
    ]);

    const normalize = (value) => value.toLowerCase();

    const normalizedSet = (values) => {
        return new Set(Array.from(values, normalize));
    };

    const keywordNames = normalizedSet(keywords);
    const typeNames = normalizedSet(types);
    const builtinNames = normalizedSet(builtins);
    const literalNames = normalizedSet(literals);

    function highlight(codeElement) {
        if (codeElement.dataset.tafoHighlighted === "true") {
            return;
        }

        const source = codeElement.textContent;
        const fragment = document.createDocumentFragment();

        const tokens =
            /\/\/[^\r\n]*|\/\*[\s\S]*?(?:\*\/|$)|"(?:\\[\s\S]|[^"\\])*"|'(?:\\[\s\S]|[^'\\])*'|(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?|[\p{L}_][\p{L}\p{M}\p{N}_\u200c\u200d]*|->|==|!=|<=|>=|&&|\|\||[+\-*/%=<>!]/gu;

        let previousEnd = 0;

        for (const match of source.matchAll(tokens)) {
            const token = match[0];
            const start = match.index;

            fragment.append(
                document.createTextNode(
                    source.slice(previousEnd, start)
                )
            );

            let tokenClass = "";

            if (token.startsWith("//") || token.startsWith("/*")) {
                tokenClass = "tafo-comment";
            } else if (token.startsWith('"') || token.startsWith("'")) {
                tokenClass = "tafo-string";
            } else if (/^(?:\d|\.\d)/u.test(token)) {
                tokenClass = "tafo-number";
            } else {
                const name = normalize(token);

                if (keywordNames.has(name)) {
                    tokenClass = "tafo-keyword";
                } else if (typeNames.has(name)) {
                    tokenClass = "tafo-type";
                } else if (literalNames.has(name)) {
                    tokenClass = "tafo-literal";
                } else if (builtinNames.has(name)) {
                    tokenClass = "tafo-builtin";
                } else if (
                    /^[\p{L}_]/u.test(token) &&
                    /^\s*\(/u.test(source.slice(start + token.length))
                ) {
                    tokenClass = "tafo-function";
                } else if (
                    /^(?:->|==|!=|<=|>=|&&|\|\||[+\-*/%=<>!])$/u.test(token)
                ) {
                    tokenClass = "tafo-operator";
                }
            }

            if (tokenClass) {
                const span = document.createElement("span");

                span.className = tokenClass;
                span.textContent = token;

                fragment.append(span);
            } else {
                fragment.append(document.createTextNode(token));
            }

            previousEnd = start + token.length;
        }

        fragment.append(
            document.createTextNode(source.slice(previousEnd))
        );

        codeElement.replaceChildren(fragment);
        codeElement.dataset.tafoHighlighted = "true";
    }

    document
        .querySelectorAll(".code-panel pre code.language-tafo")
        .forEach(highlight);
})();

/* رنگ‌بندی نمونه‌های ترمینال TaleForger */

(() => {
    const commands = new Set([
        "run", "new", "init",
        "install", "remove", "uninstall",
        "list", "ls", "info", "reinstall",
        "update-pkg", "update_package",
        "help", "version", "ver", "repo",
        "lang", "templates", "template"
    ]);

    const languageCommands = new Set([
        "set", "error", "list", "reset"
    ]);

    document.querySelectorAll(
        ".code-panel pre code.language-bash, " +
        ".code-panel pre code.language-shell, " +
        ".code-panel pre code.language-terminal"
    ).forEach((element) => {
        if (element.dataset.terminalHighlighted === "true") {
            return;
        }

        const source = element.textContent;
        const fragment = document.createDocumentFragment();

        const tokens =
            /#[^\r\n]*|"(?:\\[\s\S]|[^"\\])*"|'[^']*'|[^\s]+/g;

        let previousEnd = 0;
        let wordIndex = 0;
        let isTaleForgerCommand = false;
        let subcommand = "";

        for (const match of source.matchAll(tokens)) {
            const token = match[0];
            const gap = source.slice(previousEnd, match.index);

            if (/[\r\n]/.test(gap)) {
                wordIndex = 0;
                isTaleForgerCommand = false;
                subcommand = "";
            }

            fragment.append(document.createTextNode(gap));

            const normalized = token.toLowerCase();
            let tokenClass = "";

            if (token.startsWith("#")) {
                tokenClass = "terminal-comment";
            } else if (
                token.startsWith('"') ||
                token.startsWith("'")
            ) {
                tokenClass = "terminal-string";
            } else if (
                wordIndex === 0 &&
                /^(?:taleforger|taleforger\.exe)$/i.test(token)
            ) {
                tokenClass = "terminal-program";
                isTaleForgerCommand = true;
            } else if (/^--?[\p{L}]/u.test(token)) {
                tokenClass = "terminal-flag";
            } else if (
                isTaleForgerCommand &&
                wordIndex === 1 &&
                commands.has(normalized)
            ) {
                tokenClass = "terminal-command";
                subcommand = normalized;
            } else if (
                isTaleForgerCommand &&
                subcommand === "lang" &&
                wordIndex === 2 &&
                languageCommands.has(normalized)
            ) {
                tokenClass = "terminal-command";
            } else if (
                /^(?:https?:\/\/|github:)/i.test(token) ||
                /\.(?:tafo|json|zip|vsix)$/i.test(token) ||
                /^(?:\.{1,2}[\\/]|[A-Za-z]:[\\/])/.test(token) ||
                token === "."
            ) {
                tokenClass = "terminal-path";
            }

            if (tokenClass) {
                const span = document.createElement("span");

                span.className = tokenClass;
                span.textContent = token;

                fragment.append(span);
            } else {
                fragment.append(document.createTextNode(token));
            }

            previousEnd = match.index + token.length;
            wordIndex++;
        }

        fragment.append(
            document.createTextNode(source.slice(previousEnd))
        );

        element.replaceChildren(fragment);
        element.dataset.terminalHighlighted = "true";
    });
})();

/* رنگ‌بندی JSON */

(() => {
    document.querySelectorAll(
        ".code-panel pre code.language-json"
    ).forEach((element) => {
        if (element.dataset.jsonHighlighted === "true") {
            return;
        }

        const source = element.textContent;
        const fragment = document.createDocumentFragment();

        const tokens =
            /\/\/[^\r\n]*|\/\*[\s\S]*?(?:\*\/|$)|"(?:\\[\s\S]|[^"\\])*"|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?|true|false|null|[{}[\],:]/g;

        let previousEnd = 0;

        for (const match of source.matchAll(tokens)) {
            const token = match[0];
            const start = match.index;

            fragment.append(
                document.createTextNode(
                    source.slice(previousEnd, start)
                )
            );

            let tokenClass = "";

            if (
                token.startsWith("//") ||
                token.startsWith("/*")
            ) {
                tokenClass = "json-comment";
            } else if (token.startsWith('"')) {
                const next = source
                    .slice(start + token.length)
                    .trimStart();

                tokenClass = next.startsWith(":")
                    ? "json-key"
                    : "json-string";
            } else if (/^-?\d/.test(token)) {
                tokenClass = "json-number";
            } else if (
                token === "true" ||
                token === "false" ||
                token === "null"
            ) {
                tokenClass = "json-literal";
            } else if (
                token === ":" ||
                token === "," ||
                token === "{" ||
                token === "}" ||
                token === "[" ||
                token === "]"
            ) {
                tokenClass = "json-punctuation";
            }

            if (tokenClass) {
                const span = document.createElement("span");

                span.className = tokenClass;
                span.textContent = token;

                fragment.append(span);
            } else {
                fragment.append(document.createTextNode(token));
            }

            previousEnd = start + token.length;
        }

        fragment.append(
            document.createTextNode(source.slice(previousEnd))
        );

        element.replaceChildren(fragment);
        element.dataset.jsonHighlighted = "true";
    });
})();