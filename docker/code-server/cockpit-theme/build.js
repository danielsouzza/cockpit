// Gera themes/cockpit-dark.json e themes/cockpit-light.json a partir das
// cores do Cockpit (resources/css/app.css). Mudou paleta → `node build.js`.
const fs = require('fs');
const path = require('path');

const palettes = {
    dark: {
        name: 'Cockpit',
        type: 'dark',
        bg: '#0b0d11', // --color-bg
        surface: '#12151b', // --color-surface
        raised: '#1a1d23', // --color-neutral-900
        hover: '#2b3038', // --color-neutral-800
        text: '#e7e9ee', // --color-text
        muted: '#7d8490', // --color-neutral-500
        faint: '#464c55', // --color-neutral-700
        border: '#ffffff13', // --color-divider
        accent: '#5b9df5', // --color-accent
        accentText: '#0b0d11',
        accentSoft: '#25456f', // --color-accent-800
        accentFaint: '#182b45', // --color-accent-900
        error: '#f07c82',
        warning: '#e0a86a',
        success: '#7fc98f',
        syntax: {
            comment: '#5f6671', keyword: '#b69cf6', string: '#9ece8b', number: '#e0a86a',
            func: '#5b9df5', type: '#7fd1d1', variable: '#e7e9ee', property: '#a9cdfb',
            tag: '#f07c82', attribute: '#8dbaf5', punctuation: '#9ea5b0', regexp: '#e6c07b',
        },
    },
    light: {
        name: 'Cockpit Claro',
        type: 'light',
        bg: '#ffffff',
        surface: '#f2f4f7', // --color-neutral-100
        raised: '#ffffff',
        hover: '#e2e5ea', // --color-neutral-200
        text: '#1a1d23', // --color-neutral-900
        muted: '#5f6671', // --color-neutral-600
        faint: '#9ea5b0', // --color-neutral-400
        border: '#0000001a',
        accent: '#437fd6', // --color-accent-600
        accentText: '#ffffff',
        accentSoft: '#d9e8fe', // --color-accent-200
        accentFaint: '#eef5ff', // --color-accent-100
        error: '#c2414b',
        warning: '#b5651d',
        success: '#2f7d3a',
        syntax: {
            comment: '#8a919c', keyword: '#7c4dcc', string: '#2f7d3a', number: '#b5651d',
            func: '#2f6fd0', type: '#0f7c80', variable: '#1a1d23', property: '#33619f',
            tag: '#c2414b', attribute: '#437fd6', punctuation: '#5f6671', regexp: '#a0661a',
        },
    },
};

function theme(p) {
    const s = p.syntax;
    const colors = {
        focusBorder: p.accent,
        foreground: p.text,
        descriptionForeground: p.muted,
        disabledForeground: p.faint,
        errorForeground: p.error,
        'icon.foreground': p.muted,
        'widget.border': p.border,
        'widget.shadow': p.type === 'dark' ? '#00000099' : '#00000026',
        'selection.background': p.accentSoft,
        'textLink.foreground': p.accent,
        'textLink.activeForeground': p.accent,
        'progressBar.background': p.accent,
        'sash.hoverBorder': p.accent,
        'scrollbarSlider.background': p.faint + '55',
        'scrollbarSlider.hoverBackground': p.faint + '88',
        'scrollbarSlider.activeBackground': p.faint + 'aa',
        'scrollbar.shadow': '#00000000',

        'titleBar.activeBackground': p.surface,
        'titleBar.activeForeground': p.text,
        'titleBar.inactiveBackground': p.surface,
        'titleBar.inactiveForeground': p.muted,
        'titleBar.border': p.border,
        'menu.background': p.raised,
        'menu.foreground': p.text,
        'menu.selectionBackground': p.accentSoft,
        'menu.selectionForeground': p.text,
        'menu.separatorBackground': p.border,
        'menu.border': p.border,
        'commandCenter.background': p.bg,
        'commandCenter.border': p.border,

        'activityBar.background': p.surface,
        'activityBar.foreground': p.text,
        'activityBar.inactiveForeground': p.muted,
        'activityBar.border': p.border,
        'activityBar.activeBorder': p.accent,
        'activityBarBadge.background': p.accent,
        'activityBarBadge.foreground': p.accentText,

        'sideBar.background': p.surface,
        'sideBar.foreground': p.text,
        'sideBar.border': p.border,
        'sideBarTitle.foreground': p.muted,
        'sideBarSectionHeader.background': p.surface,
        'sideBarSectionHeader.foreground': p.muted,
        'sideBarSectionHeader.border': p.border,

        'list.activeSelectionBackground': p.accentSoft,
        'list.activeSelectionForeground': p.text,
        'list.inactiveSelectionBackground': p.hover,
        'list.inactiveSelectionForeground': p.text,
        'list.hoverBackground': p.hover + '99',
        'list.focusOutline': p.accent,
        'list.highlightForeground': p.accent,
        'list.errorForeground': p.error,
        'list.warningForeground': p.warning,
        'tree.indentGuidesStroke': p.border,

        'editorGroupHeader.tabsBackground': p.surface,
        'editorGroupHeader.tabsBorder': p.border,
        'editorGroup.border': p.border,
        'tab.activeBackground': p.bg,
        'tab.activeForeground': p.text,
        'tab.activeBorderTop': p.accent,
        'tab.inactiveBackground': p.surface,
        'tab.inactiveForeground': p.muted,
        'tab.hoverBackground': p.bg,
        'tab.border': p.border,
        'breadcrumb.background': p.bg,
        'breadcrumb.foreground': p.muted,
        'breadcrumb.focusForeground': p.text,

        'editor.background': p.bg,
        'editor.foreground': p.text,
        'editorLineNumber.foreground': p.faint,
        'editorLineNumber.activeForeground': p.muted,
        'editorCursor.foreground': p.accent,
        'editor.selectionBackground': p.accentSoft,
        'editor.inactiveSelectionBackground': p.accentFaint,
        'editor.selectionHighlightBackground': p.accentFaint,
        'editor.wordHighlightBackground': p.accentFaint,
        'editor.findMatchBackground': p.accent + '66',
        'editor.findMatchHighlightBackground': p.accent + '33',
        'editor.lineHighlightBackground': p.surface,
        'editor.lineHighlightBorder': '#00000000',
        'editorIndentGuide.background1': p.border,
        'editorIndentGuide.activeBackground1': p.faint,
        'editorWhitespace.foreground': p.faint + '88',
        'editorBracketMatch.background': p.accentFaint,
        'editorBracketMatch.border': p.accent + '88',
        'editorWidget.background': p.raised,
        'editorWidget.border': p.border,
        'editorSuggestWidget.background': p.raised,
        'editorSuggestWidget.border': p.border,
        'editorSuggestWidget.selectedBackground': p.accentSoft,
        'editorSuggestWidget.highlightForeground': p.accent,
        'editorHoverWidget.background': p.raised,
        'editorHoverWidget.border': p.border,
        'editorError.foreground': p.error,
        'editorWarning.foreground': p.warning,
        'editorGutter.addedBackground': p.success,
        'editorGutter.modifiedBackground': p.accent,
        'editorGutter.deletedBackground': p.error,
        'minimap.background': p.bg,
        'editorOverviewRuler.border': '#00000000',

        'input.background': p.bg,
        'input.foreground': p.text,
        'input.border': p.border,
        'input.placeholderForeground': p.faint,
        'inputOption.activeBorder': p.accent,
        'dropdown.background': p.raised,
        'dropdown.border': p.border,
        'button.background': p.accent,
        'button.foreground': p.accentText,
        'button.hoverBackground': p.accent + 'dd',
        'button.secondaryBackground': p.hover,
        'button.secondaryForeground': p.text,
        'badge.background': p.accentSoft,
        'badge.foreground': p.text,
        'checkbox.background': p.bg,
        'checkbox.border': p.border,

        'panel.background': p.surface,
        'panel.border': p.border,
        'panelTitle.activeForeground': p.text,
        'panelTitle.inactiveForeground': p.muted,
        'panelTitle.activeBorder': p.accent,
        'terminal.background': p.bg,
        'terminal.foreground': p.text,
        'terminalCursor.foreground': p.accent,
        'terminal.selectionBackground': p.accentSoft,
        'terminal.ansiBlack': p.type === 'dark' ? '#2b3038' : '#1a1d23',
        'terminal.ansiRed': s.tag,
        'terminal.ansiGreen': s.string,
        'terminal.ansiYellow': s.number,
        'terminal.ansiBlue': s.func,
        'terminal.ansiMagenta': s.keyword,
        'terminal.ansiCyan': s.type,
        'terminal.ansiWhite': p.type === 'dark' ? '#c6cbd3' : '#5f6671',
        'terminal.ansiBrightBlack': p.faint,
        'terminal.ansiBrightRed': s.tag,
        'terminal.ansiBrightGreen': s.string,
        'terminal.ansiBrightYellow': s.number,
        'terminal.ansiBrightBlue': s.property,
        'terminal.ansiBrightMagenta': s.keyword,
        'terminal.ansiBrightCyan': s.type,
        'terminal.ansiBrightWhite': p.type === 'dark' ? '#f2f4f7' : '#1a1d23',

        'statusBar.background': p.surface,
        'statusBar.foreground': p.muted,
        'statusBar.border': p.border,
        'statusBar.noFolderBackground': p.surface,
        'statusBar.debuggingBackground': p.warning,
        'statusBar.debuggingForeground': p.accentText,
        'statusBarItem.remoteBackground': p.accent,
        'statusBarItem.remoteForeground': p.accentText,
        'statusBarItem.hoverBackground': p.hover,

        'quickInput.background': p.raised,
        'quickInputList.focusBackground': p.accentSoft,
        'pickerGroup.foreground': p.accent,
        'pickerGroup.border': p.border,
        'notifications.background': p.raised,
        'notifications.border': p.border,
        'notificationCenterHeader.background': p.surface,
        'peekView.border': p.accent,
        'peekViewEditor.background': p.surface,
        'peekViewResult.background': p.raised,
        'peekViewTitle.background': p.raised,
        'diffEditor.insertedTextBackground': p.success + '26',
        'diffEditor.removedTextBackground': p.error + '26',
        'gitDecoration.modifiedResourceForeground': p.accent,
        'gitDecoration.untrackedResourceForeground': p.success,
        'gitDecoration.addedResourceForeground': p.success,
        'gitDecoration.deletedResourceForeground': p.error,
        'gitDecoration.ignoredResourceForeground': p.faint,
        'gitDecoration.conflictingResourceForeground': p.warning,
        'welcomePage.tileBackground': p.surface,
        'walkThrough.embeddedEditorBackground': p.surface,
    };

    const rule = (scope, foreground, fontStyle) => ({ scope, settings: fontStyle ? { foreground, fontStyle } : { foreground } });
    const tokenColors = [
        rule(['comment', 'punctuation.definition.comment'], s.comment, 'italic'),
        rule(['keyword', 'storage.type', 'storage.modifier', 'keyword.control', 'keyword.operator.new', 'keyword.operator.expression', 'keyword.operator.logical.python'], s.keyword),
        rule(['keyword.operator', 'punctuation', 'meta.brace'], s.punctuation),
        rule(['string', 'punctuation.definition.string', 'markup.inline.raw'], s.string),
        rule(['string.regexp', 'constant.character.escape'], s.regexp),
        rule(['constant.numeric', 'constant.language', 'constant.other', 'support.constant', 'variable.other.constant'], s.number),
        rule(['entity.name.function', 'support.function', 'meta.function-call entity.name.function', 'variable.function'], s.func),
        rule(['entity.name.type', 'entity.name.class', 'support.class', 'support.type', 'entity.other.inherited-class', 'entity.name.namespace', 'storage.type.primitive'], s.type),
        rule(['variable', 'variable.other.readwrite', 'meta.definition.variable'], s.variable),
        rule(['variable.language', 'variable.parameter'], s.property, 'italic'),
        rule(['variable.other.property', 'variable.other.object.property', 'support.variable.property', 'meta.object-literal.key', 'support.type.property-name'], s.property),
        rule(['entity.name.tag', 'punctuation.definition.tag'], s.tag),
        rule(['entity.other.attribute-name'], s.attribute),
        rule(['markup.heading', 'entity.name.section'], s.func, 'bold'),
        rule(['markup.bold'], s.number, 'bold'),
        rule(['markup.italic'], s.keyword, 'italic'),
        rule(['markup.underline.link', 'string.other.link'], s.func),
        rule(['markup.inserted'], s.string),
        rule(['markup.deleted', 'invalid'], s.tag),
        rule(['markup.changed'], s.number),
    ];

    return { name: p.name, type: p.type, semanticHighlighting: true, colors, tokenColors };
}

for (const [key, p] of Object.entries(palettes)) {
    const out = path.join(__dirname, 'themes', `cockpit-${key}.json`);
    fs.writeFileSync(out, JSON.stringify(theme(p), null, 4) + '\n');
}
