<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Fonitas\Platform\Configuration\SitePaths;
use Fonitas\Platform\Installation\InstallWizard;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
};

$root = sys_get_temp_dir() . '/fonitas-install-' . bin2hex(random_bytes(6));
mkdir($root . '/var', 0700, true);
mkdir($root . '/public', 0755, true);
SitePaths::boot($root, dirname(__DIR__));

$assert(InstallWizard::needed($root) === true, 'Missing .env starts the installation wizard');
file_put_contents($root . '/.env', "APP_PUBLIC_URL=http://localhost:8080\n");
$assert(InstallWizard::needed($root) === false, 'Existing .env skips the installation wizard');
unlink($root . '/.env');

$wizard = new InstallWizard($root);
$assert($wizard->step() === 'welcome', 'Wizard starts on the welcome step');
$assert($wizard->apply(['step' => 'welcome']) === true, 'Welcome step advances');
$assert($wizard->step() === 'site', 'Second step collects the site URL');
$assert($wizard->back() === true, 'Back returns to the previous step');
$assert($wizard->step() === 'welcome', 'Back from the site step returns to welcome');
$assert($wizard->apply(['step' => 'welcome']) === true, 'Welcome can advance again after Back');
$assert($wizard->step() === 'site', 'Second step is available again after Back');

$wizard->bindRequestOrigin('http://localhost:8080');
$assert($wizard->data()['app_public_url'] === 'http://localhost:8080', 'Wizard prefills the current local site URL');
$assert($wizard->apply([
    'step' => 'site',
    'app_public_url' => 'http://localhost:8083',
    'default_language' => 'en',
]) === true, 'Valid local site URL is accepted');
$wizard->bindRequestOrigin('http://localhost:8080');
$assert($wizard->data()['app_public_url'] === 'http://localhost:8080', 'Wizard replaces a leftover local URL from another port');
$assert($wizard->step() === 'fonitas', 'Third step collects the Fonitas installation');

$assert($wizard->apply([
    'step' => 'fonitas',
    'installation_id' => 'not-a-uuid',
    'local_trial' => '1',
]) === false, 'Invalid installation ID is rejected');
$assert($wizard->apply([
    'step' => 'fonitas',
    'installation_id' => '',
    'local_trial' => '1',
]) === true, 'Local trial can continue without an installation ID');
$assert($wizard->step() === 'database', 'Fourth step collects the database');

$assert($wizard->apply([
    'step' => 'database',
    'db_driver' => 'sqlite',
]) === true, 'SQLite needs no server credentials');
$assert($wizard->step() === 'mail', 'Fifth step collects mail');

$assert($wizard->apply([
    'step' => 'mail',
    'mail_from' => 'accounts@localhost.test',
    'mailer_dsn' => 'smtps://USERNAME:PASSWORD@smtp.your-domain.com:465',
]) === false, 'Placeholder SMTP credentials are rejected');
$assert($wizard->apply([
    'step' => 'mail',
    'mail_from' => 'accounts@localhost.test',
    'mailer_dsn' => 'null://null',
]) === true, 'Local mail sink is accepted');
$assert($wizard->step() === 'review', 'Last step reviews the .env values');

$wizard->bindRequestOrigin('http://localhost:8080');
$assert($wizard->write() === true, 'Review writes the .env file');
$assert(is_file($root . '/var/database.sqlite'), 'Wizard creates the SQLite database');
$assert(is_file($root . '/.env'), '.env exists after the wizard');
$assert((fileperms($root . '/.env') & 0777) === 0600, '.env is private');
$env = (string) file_get_contents($root . '/.env');
$assert(str_contains($env, 'APP_PUBLIC_URL="http://localhost:8080"'), '.env stores the canonical site URL');
$assert(str_contains($env, 'DB_DRIVER="sqlite"'), '.env stores the SQLite driver');
$assert(str_contains($env, 'FONITAS_SELFHOSTED_FIXTURE="true"'), 'Local trial enables the fixture license');
$assert($wizard->write() === false, 'Wizard never overwrites an existing .env');

$fresh = new InstallWizard($root);
$html = $fresh->render('en');
$assert(str_contains($html, 'https://developerpannel.fonitas.com/selfhosted'), 'Wizard links to the Developer Panel installation page');
$assert(!str_contains($html, 'value="back"'), 'First installer page has no Back button');
$assert(str_contains($html, 'install-nav'), 'Installer navigation keeps Back and Next on one row');
$fresh->apply(['step' => 'welcome']);
$html = $fresh->render('en');
$assert(str_contains($html, 'value="back"'), 'Later installer pages show a Back button');
$assert(str_contains((string) file_get_contents(dirname(__DIR__) . '/templates/install.twig'), 'install-back'), 'Back button uses a back icon');
$assert(str_contains($html, 'version ' . trim((string) file_get_contents(dirname(__DIR__) . '/VERSION'))), 'Installer page shows the package version');
$assert(is_file(dirname(__DIR__) . '/templates/install.twig'), 'Installation page is a Twig template');

foreach (glob($root . '/var/*') ?: [] as $file) {
    @unlink($file);
}
@unlink($root . '/.env');
@rmdir($root . '/var');
@rmdir($root . '/public');
@rmdir($root);

echo "Install wizard unit tests passed.\n";
