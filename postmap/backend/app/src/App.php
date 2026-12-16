<?php
declare(strict_types=1);

namespace PostMap;

/** Маршруты API. */
final class App
{
    public static function run(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        try {
            $path = self::path();
            // Без базы и без входа: проверка «жив ли сервер» и одноразовый установщик
            if ($path === '/health') {
                // версию PHP показываем только до установки (для проверки хостинга), потом — лишнего не говорим
                Http::json(Installer::installed() ? ['ok' => true, 'installed' => true]
                    : ['ok' => true, 'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'installed' => false]);
            }
            if ($path === '/install') Installer::handle();
            if (Installer::pending()) throw new ApiError(503, 'not_installed');
            Http::cors();
            self::dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $path);
        } catch (ApiError $e) {
            if ($e->status >= 500) error_log('[PostMap] ' . $e->errorCode . ': ' . $e->getMessage());
            $out = ['error' => $e->errorCode];
            if (Env::bool('APP_DEBUG')) $out['detail'] = $e->getMessage();
            Http::json($out, $e->status);
        } catch (\Throwable $e) {
            error_log('[PostMap] ' . $e);
            $out = ['error' => 'server_error'];
            if (Env::bool('APP_DEBUG')) $out['detail'] = $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
            Http::json($out, 500);
        }
    }

    /** Часть адреса после /api, например "/letters/5". */
    private static function path(): string
    {
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $pos = strpos($uri, '/api/');
        $p = $pos === false ? '/' : substr($uri, $pos + 4);
        return '/' . trim($p, '/');
    }

    private static function dispatch(string $m, string $path): void
    {
        // --- без входа ---
        if ($path === '/status' && $m === 'GET') {
            Http::json(['ok' => true, 'setup_needed' => Auth::setupNeeded(), 'langs' => I18n::LANGS]);
        }
        if ($path === '/setup' && $m === 'POST') Http::json(Auth::setup(Http::body()));
        if ($path === '/login' && $m === 'POST') Http::json(Auth::login(Http::body()));

        // --- дальше только после входа ---
        $uid = Auth::requireUser();
        $id = 0;
        if (preg_match('#^/(\w+)/(\d+)(/\w+)?$#', $path, $mm)) {
            $id = (int)$mm[2];
            $path = '/' . $mm[1] . '/:id' . ($mm[3] ?? '');
        }

        switch ("$m $path") {
            case 'POST /logout': Auth::logout(); Http::json(['ok' => true]);
            case 'POST /logout-all': Auth::logoutAll($uid); Http::json(['ok' => true]);
            case 'GET /me': Http::json(Auth::publicUser($uid));
            case 'PATCH /me':
                $b = Http::body();
                if (I18n::valid($b['lang'] ?? null)) {
                    Db::exec('UPDATE users SET lang = ? WHERE id = ?', [$b['lang'], $uid]);
                    // стандартные папки переименовываются на новом языке
                    foreach (Db::all('SELECT id, key_name FROM folders WHERE user_id = ? AND key_name IS NOT NULL', [$uid]) as $f) {
                        Db::exec('UPDATE folders SET name = ? WHERE id = ?', [I18n::folderName($f['key_name'], $b['lang']), $f['id']]);
                    }
                }
                $name = Http::str($b, 'name', 100);
                if ($name !== null) Db::exec('UPDATE users SET name = ? WHERE id = ?', [$name, $uid]);
                Http::json(Auth::publicUser($uid));
            case 'POST /password': Auth::changePassword($uid, Http::body()); Http::json(['ok' => true]);

            case 'GET /folders': Http::json(Folders::list($uid));
            case 'POST /folders': Http::json(Folders::create($uid, Http::body()), 201);
            case 'PATCH /folders/:id': Http::json(Folders::update($uid, $id, Http::body()));
            case 'DELETE /folders/:id': Folders::delete($uid, $id); Http::json(['ok' => true]);

            case 'GET /letters': Http::json(Letters::list($uid, $_GET));
            case 'POST /letters': Http::json(Letters::create($uid), 201);
            case 'GET /letters/:id': Http::json(Letters::get($uid, $id));
            case 'PATCH /letters/:id': Http::json(Letters::update($uid, $id, Http::body()));
            case 'DELETE /letters/:id': Letters::delete($uid, $id); Http::json(['ok' => true]);
            case 'POST /letters/:id/analyze': Http::json(Letters::analyze($uid, $id));
            case 'POST /letters/:id/translate': Http::json(Letters::translate($uid, $id));

            case 'GET /files/:id': Storage::stream($uid, $id);
            case 'GET /upcoming': Http::json(Letters::upcoming($uid));

            case 'GET /rules': Http::json(Rules::list($uid));
            case 'DELETE /rules/:id': Rules::delete($uid, $id); Http::json(['ok' => true]);
        }
        throw new ApiError(404, 'not_found');
    }
}
