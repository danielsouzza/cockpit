// Põe o tema Cockpit como padrão do editor — só se ninguém escolheu um
// tema ainda (trocar pela UI continua valendo). settings.json com
// comentário (JSONC) não é mexido.
// Uso: node theme-default.js <user-data-dir>
const fs = require('fs');
const path = require('path');

const file = path.join(process.argv[2], 'User', 'settings.json');
let settings = {};
try {
    settings = JSON.parse(fs.readFileSync(file, 'utf8'));
} catch (e) {
    if (e.code !== 'ENOENT') process.exit(0);
}
if (settings['workbench.colorTheme']) process.exit(0);

settings['workbench.colorTheme'] = 'Cockpit';
fs.mkdirSync(path.dirname(file), { recursive: true });
fs.writeFileSync(file, JSON.stringify(settings, null, 4) + '\n');
