// Gera o languagepacks.json do code-server a partir dos pacotes de idioma
// instalados. O servidor só grava esse índice quando ele mesmo instala a
// extensão (pela UI); instalando pela CLI no entrypoint o arquivo não
// nasce e o --locale cai silenciosamente pro inglês.
// Uso: node languagepacks.js <user-data-dir>
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

const dataDir = process.argv[2];
const extDir = path.join(dataDir, 'extensions');
const installed = JSON.parse(fs.readFileSync(path.join(extDir, 'extensions.json'), 'utf8'));
const packs = {};

for (const ext of installed) {
    const location = ext.location.fsPath || ext.location.path;
    let manifest;
    try {
        manifest = JSON.parse(fs.readFileSync(path.join(location, 'package.json'), 'utf8'));
    } catch {
        continue;
    }
    for (const loc of manifest.contributes?.localizations ?? []) {
        const id = loc.languageId.toLowerCase();
        const translations = {};
        for (const t of loc.translations ?? []) translations[t.id] = path.join(location, t.path);
        packs[id] = {
            hash: crypto.createHash('md5').update(`${ext.identifier.id}@${ext.version}`).digest('hex'),
            extensions: [{ extensionIdentifier: ext.identifier, version: ext.version }],
            translations,
            label: loc.localizedLanguageName || loc.languageName || id,
        };
    }
}

fs.writeFileSync(path.join(dataDir, 'languagepacks.json'), JSON.stringify(packs));
console.log('languagepacks.json:', Object.keys(packs).join(', ') || '(nenhum)');
