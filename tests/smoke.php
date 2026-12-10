<?php

// Run locally with no argument, or verify Packagist with: LARAVEL_VERSION=13 php tests/smoke.php 0.3.0.
$root = dirname(__DIR__);
$publishedVersion = $argv[1] ?? null;
$laravelVersion = getenv('LARAVEL_VERSION') ?: '12';
if (! in_array($laravelVersion, ['12', '13'], true)) {
    throw new InvalidArgumentException('Expected LARAVEL_VERSION to be 12 or 13.');
}
if ($publishedVersion !== null && ! preg_match('/^\d+\.\d+\.\d+$/D', $publishedVersion)) {
    throw new InvalidArgumentException('Expected a stable release version such as 0.2.0.');
}
$temporary = sys_get_temp_dir().'/laravel-poizon-smoke-'.bin2hex(random_bytes(8));
mkdir($temporary, 0700, true);

function run(array $command, string $directory): void
{
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $directory);
    if (! is_resource($process) || proc_close($process) !== 0) {
        throw new RuntimeException('Command failed: '.implode(' ', $command));
    }
}

function removeDirectory(string $directory): void
{
    foreach (new FilesystemIterator($directory) as $entry) {
        if ($entry->isDir() && ! $entry->isLink()) {
            removeDirectory($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($directory);
}

try {
    if ($publishedVersion === null) {
        run(['composer', 'archive', '--format=zip', '--dir='.$temporary, '--file=package'], $root);
        $archive = new ZipArchive;
        if ($archive->open($temporary.'/package.zip') !== true) {
            throw new RuntimeException('Cannot open package archive.');
        }
        foreach ([
            'src/PoizonServiceProvider.php',
            'src/Contracts/CatalogRequestAdmission.php',
            'src/Data/CatalogRequestAttempt.php',
            'config/poizon.php',
            'database/migrations/2026_11_17_210000_create_poizon_authorizations.php',
            'LICENSE',
            'README.md',
        ] as $file) {
            if ($archive->locateName($file) === false) {
                throw new RuntimeException('Missing distribution file: '.$file);
            }
        }
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $name = $archive->getNameIndex($index);
            if (preg_match('~^(vendor/|tests/|\.git/|\.github/|\.env(?:\.|$)|composer\.lock$|\.phpunit)~', $name)) {
                throw new RuntimeException('Unexpected distribution file: '.$name);
            }
        }
        $package = json_decode($archive->getFromName('composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $archive->close();
        $package['version'] = '0.1.0';
        $package['dist'] = ['type' => 'zip', 'url' => 'file://'.$temporary.'/package.zip'];
    }

    run(['composer', 'create-project', 'laravel/laravel', $temporary.'/app', '^'.$laravelVersion.'.0', '--no-install', '--no-scripts', '--no-interaction'], $temporary);
    $application = $temporary.'/app';
    $manifest = json_decode(file_get_contents($application.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    if ($publishedVersion === null) {
        $manifest['repositories'] = [['type' => 'package', 'package' => $package]];
        $manifest['require']['muscobytes/laravel-poizon'] = '^0.1';
    } else {
        unset($manifest['repositories']);
    }
    unset($manifest['require-dev']);
    file_put_contents($application.'/composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    if ($publishedVersion === null) {
        run(['composer', 'install', '--no-dev', '--prefer-dist', '--no-interaction', '--no-progress'], $application);
    } else {
        run(['composer', 'require', 'muscobytes/laravel-poizon:^'.$publishedVersion, '--update-no-dev', '--prefer-dist', '--no-interaction', '--no-progress'], $application);
    }

    file_put_contents($application.'/.env', "APP_ENV=testing\nAPP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=\nDB_CONNECTION=sqlite\nDB_DATABASE=".$application."/database/database.sqlite\nCACHE_STORE=array\n");
    touch($application.'/database/database.sqlite');
    run([PHP_BINARY, 'artisan', 'list'], $application);
    run([PHP_BINARY, 'artisan', 'vendor:publish', '--tag=poizon-config', '--force'], $application);
    if (! is_file($application.'/config/poizon.php')) {
        throw new RuntimeException('Configuration was not published.');
    }
    run([PHP_BINARY, 'artisan', 'migrate', '--force'], $application);
    run([PHP_BINARY, 'artisan', 'migrate', '--force'], $application);
    run([PHP_BINARY, 'artisan', 'config:cache'], $application);
    file_put_contents($application.'/check-package.php', <<<'PHP'
<?php

use Illuminate\Support\Facades\Http;
use Muscobytes\Poizon\Contracts\CatalogRequestAdmission;
use Muscobytes\Poizon\Data\AuthorizationReference;
use Muscobytes\Poizon\Data\CatalogRequestAttempt;
use Muscobytes\Poizon\Data\Requests\SkuDetailQuery;
use Muscobytes\Poizon\Data\Requests\SkuPriceQuery;
use Muscobytes\Poizon\Data\TokenSet;
use Muscobytes\Poizon\Enums\Operation;
use Muscobytes\Poizon\Enums\RequestState;
use Muscobytes\Poizon\Exceptions\RequestAdmissionException;
use Muscobytes\Poizon\PoizonClient;
use Muscobytes\Poizon\Services\AuthorizationManager;

require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
Illuminate\Support\Facades\Http::preventStrayRequests();
if (! $app->providerIsLoaded(Muscobytes\Poizon\PoizonServiceProvider::class)) {
    throw new RuntimeException('Package auto-discovery failed.');
}
if (! array_key_exists('poizon:oauth:refresh', $kernel->all())) {
    throw new RuntimeException('Refresh command is missing.');
}
foreach (['poizon_authorizations', 'poizon_connections'] as $table) {
    if (! Illuminate\Support\Facades\Schema::hasTable($table)) {
        throw new RuntimeException('Missing table: '.$table);
    }
}
if (Illuminate\Support\Facades\DB::table('migrations')->where('migration', '2026_11_17_210000_create_poizon_authorizations')->count() !== 1) {
    throw new RuntimeException('Migration history changed.');
}
if ($app['config']->get('poizon.open_platform.app_key') !== null) {
    throw new RuntimeException('Smoke test must not use production credentials.');
}
$spuQuery = Muscobytes\Poizon\Data\Requests\SpuListQuery::fromArray([
    'querySku' => false, 'modifyStartTime' => '1787786149000', 'modifyEndTime' => 1787786149000,
]);
if ($spuQuery->parameters() !== ['querySku' => false, 'modifyStartTime' => 1787786149000, 'modifyEndTime' => 1787786149000]
    || (new Muscobytes\Poizon\Data\Requests\SkuListQuery(modifyStartTime: '1787181701000'))->parameters() !== ['modifyStartTime' => 1787181701000]
    || Muscobytes\Poizon\Data\Spu::fromArray(['distSpuId' => 12345])->distSpuId !== '12345') {
    throw new RuntimeException('Catalog API from the release is missing.');
}
$installed = Composer\InstalledVersions::getPrettyVersion('muscobytes/laravel-poizon');
if (($argv[1] ?? '') !== '') {
    if (ltrim($installed, 'v') !== $argv[1]
        || array_key_exists('repositories', json_decode(file_get_contents(__DIR__.'/composer.json'), true, flags: JSON_THROW_ON_ERROR))) {
        throw new RuntimeException('Published version or default Packagist configuration mismatch.');
    }
}
if (explode('.', Illuminate\Foundation\Application::VERSION)[0] !== ($argv[2] ?? '')) {
    throw new RuntimeException('Unexpected Laravel version.');
}
$published = $argv[1] ?? '';
if ($published === '' || version_compare($published, '0.3.0', '>=')) {
    $app['config']->set('poizon.open_platform.app_key', 'smoke-test-app-key');
    $app['config']->set('poizon.open_platform.app_secret', 'smoke-test-app-secret');
    $app->make(AuthorizationManager::class)->save('global', new TokenSet(
        'smoke-open-id', 'smoke-access-token', 'smoke-refresh-token',
        new DateTimeImmutable('+1 hour'), new DateTimeImmutable('+2 hours'), 'all',
    ));
    $admission = new class implements CatalogRequestAdmission
    {
        public ?CatalogRequestAttempt $attempt = null;

        public bool $backoffAllows = false;

        public function admit(CatalogRequestAttempt $attempt): bool
        {
            $this->attempt = $attempt;
            $this->backoffAllows = $attempt->checkBackoff();

            return false;
        }
    };
    $app->instance(CatalogRequestAdmission::class, $admission);
    Http::fake(['*querySkuList' => Http::response(['code' => 200, 'data' => ['skuList' => []]])]);
    try {
        $app->make(PoizonClient::class)->querySkuList(AuthorizationReference::forConnection('global'));
        throw new RuntimeException('The installed catalog admission must be able to refuse an attempt.');
    } catch (RequestAdmissionException $exception) {
        if ($exception->context->requestState !== RequestState::NotSent || $exception->context->attempts !== 0
            || $admission->attempt?->operation !== Operation::SkuList || $admission->attempt->connection !== 'global'
            || $admission->attempt->attempt !== 1 || ! $admission->backoffAllows || Http::recorded()->isNotEmpty()) {
            throw new RuntimeException('The installed catalog admission returned an unexpected result.');
        }
    }
    echo "Catalog admission smoke passed.\n";
    $app->forgetInstance(CatalogRequestAdmission::class);
}
if ($published === '' || version_compare($published, '0.3.2', '>=')) {
    Http::fake([
        '*querySkuDetail' => Http::response(['code' => 200, 'data' => ['skuList' => [['dwSpuId' => -1111, 'dwSkuId' => '-1112']]]]),
        '*querySkuBidPrice' => Http::response(['code' => 200, 'data' => ['items' => [['dwSkuId' => '-1112'], ['dwSkuId' => 42]]]]),
    ]);
    $authorization = AuthorizationReference::forConnection('global');
    $client = $app->make(PoizonClient::class);
    $sku = $client->querySkuDetail($authorization, new SkuDetailQuery(dwSpuId: '-1111', dwSkuId: [-1112]))->data->skuList[0];
    if ($sku->dwSpuId !== '-1111' || $sku->dwSkuId !== '-1112') {
        throw new RuntimeException('The installed catalog API did not preserve signed SKU identifiers.');
    }
    $prices = $client->querySkuBidPrice($authorization, new SkuPriceQuery(['-9223372036854775808', '9223372036854775807']));
    if (array_column($prices->data->items, 'dwSkuId') !== ['-1112', '42']) {
        throw new RuntimeException('The installed catalog API did not preserve signed price identifiers.');
    }
    $detailRequests = Http::recorded(fn ($request) => str_ends_with($request->url(), '/querySkuDetail')
        && ($request->data()['dwSpuId'] ?? null) === -1111 && ($request->data()['dwSkuId'] ?? null) === [-1112]);
    $priceRequests = Http::recorded(fn ($request) => str_ends_with($request->url(), '/querySkuBidPrice')
        && str_contains($request->body(), '"dwSkuIds":[-9223372036854775808,9223372036854775807]'));
    if ($detailRequests->count() !== 1 || $priceRequests->count() !== 1) {
        throw new RuntimeException('The installed catalog API did not send signed identifiers as JSON integers.');
    }
    echo "Signed catalog IDs smoke passed.\n";
}
echo 'Laravel version: '.Illuminate\Foundation\Application::VERSION."\n";
echo 'Installed package version: '.$installed."\n";
if ($published !== '') {
    echo 'Installed package reference: '.Composer\InstalledVersions::getReference('muscobytes/laravel-poizon')."\n";
}
echo "Package installation smoke passed.\n";
PHP);
    run([PHP_BINARY, 'check-package.php', $publishedVersion ?? '', $laravelVersion], $application);
} finally {
    removeDirectory($temporary);
}
