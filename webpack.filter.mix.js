const mix = require('laravel-mix');
const fs = require('fs');
const manifestPath = 'public/mix-manifest.json';
const existingManifest = fs.existsSync(manifestPath) ? JSON.parse(fs.readFileSync(manifestPath, 'utf8')) : {};
mix.js('resources/js/front/filter/app.js', 'public/js/filter.js').vue().disableNotifications();
mix.then(() => {
    const generatedManifest = JSON.parse(fs.readFileSync(manifestPath, 'utf8'));
    fs.writeFileSync(manifestPath, JSON.stringify({ ...existingManifest, ...generatedManifest }, null, 4) + '\n');
});
