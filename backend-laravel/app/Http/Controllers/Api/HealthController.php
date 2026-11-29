<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class HealthController extends Controller
{
    /**
     * Point de santé utilisé par le health check de Render (et par le frontend
     * pour vérifier que l'API répond). Volontairement synchrone : il doit
     * répondre en quelques millisecondes, même si la base est indisponible.
     *
     * Avec ?db=1, on teste aussi la connexion à la base (diagnostic, peut
     * prendre plusieurs secondes si la base est injoignable).
     */
    public function __invoke(Request $request): JsonResponse
    {
        $payload = [
            'status' => 'ok',
            'service' => 'autolara-backend',
            'time' => now()->toIso8601String(),
        ];

        if ($request->boolean('db')) {
            try {
                DB::select('select 1');
                $payload['database'] = 'up';
            } catch (\Throwable $e) {
                $payload['database'] = 'down';
                $payload['status'] = 'degraded';
                // Diagnostic temporaire : permet de lire l'erreur exacte de
                // connexion sans avoir accès aux logs Render. A retirer (ou
                // à gate derriere config('app.debug')) une fois la base
                // rétablie.
                $payload['database_error'] = mb_substr($e->getMessage(), 0, 400);
                $connection = DB::connection();
                $payload['database_target'] = sprintf(
                    '%s@%s:%s/%s',
                    $connection->getConfig('username'),
                    $connection->getConfig('host'),
                    $connection->getConfig('port'),
                    $connection->getConfig('database'),
                );
            }
        }

        return response()->json($payload, $payload['status'] === 'ok' ? 200 : 503);
    }

    /**
     * DIAGNOSTIC TEMORAIRE : expose la configuration DB effective (sans
     * aucun mot de passe) et teste les combinaisons host/creds afin de
     * trouver ce qui permet réellement de joindre PostgreSQL.
     * A supprimer une fois la base rétablie.
     */
    public function probe(): JsonResponse
    {
        set_time_limit(60);

        $config = config('database.connections.pgsql');
        $url = (string) ($config['url'] ?? '');
        $urlParts = $url !== '' ? (parse_url(str_replace('postgresql://', 'http://', $url)) ?: []) : [];

        $meta = [
            'db_host_env' => env('DB_HOST'),
            'db_port_env' => env('DB_PORT'),
            'db_database_env' => env('DB_DATABASE'),
            'db_username_env' => env('DB_USERNAME'),
            'db_password_set' => (bool) env('DB_PASSWORD'),
            'database_url_set' => $url !== '',
            'database_url_host' => $urlParts['host'] ?? null,
            'database_url_port' => $urlParts['port'] ?? null,
            'database_url_path' => isset($urlParts['path']) ? ltrim($urlParts['path'], '/') : null,
            'database_url_user' => $urlParts['user'] ?? null,
            'database_url_password_set' => isset($urlParts['pass']),
            'effective_host' => DB::connection()->getConfig('host'),
            'effective_user' => DB::connection()->getConfig('username'),
            'effective_database' => DB::connection()->getConfig('database'),
        ];

        // Candidats : stem de DB_HOST + stem de DATABASE_URL
        $stems = [];
        foreach ([$config['host'] ?? '', $urlParts['host'] ?? ''] as $h) {
            if ($h === '') continue;
            $short = preg_replace('/\..*$/', '', $h);
            $stems[] = preg_replace('/\d+$/', '', $short);
        }
        $stems = array_values(array_unique($stems));

        $regions = ['oregon', 'ohio', 'virginia', 'frankfurt', 'singapore'];
        $candidates = [];
        foreach ($stems as $stem) {
            foreach (['', '1'] as $n) {
                $short = $stem . $n;
                $candidates[] = $short; // hostname interne sans domaine
                foreach ($regions as $region) {
                    $candidates[] = "{$short}.{$region}-postgres.render.com";
                }
            }
        }
        $candidates = array_values(array_unique($candidates));

        $attempts = [];

        // 1) Comportement actuel (DATABASE_URL prioritaire)
        $attempts['actuel (DATABASE_URL prioritaire)'] = $this->tryConnect(null, true);

        // 2) Sans DATABASE_URL, avec DB_HOST tel quel
        $attempts['DB_* (sans DATABASE_URL) + DB_HOST actuel'] = $this->tryConnect(
            (string) $config['host'],
            false,
        );

        // 3) Sans DATABASE_URL, chaque candidat résolvable
        foreach ($candidates as $host) {
            $ip = gethostbyname($host);
            if ($ip === $host) {
                continue; // non résolvable ici
            }
            $errno = 0;
            $errstr = '';
            $socket = @fsockopen($host, 5432, $errno, $errstr, 4);
            if (! $socket) {
                $attempts[$host] = ['ok' => false, 'error' => 'tcp: '.mb_substr($errstr ?: 'echec', 0, 80)];
                continue;
            }
            fclose($socket);
            $attempts[$host] = $this->tryConnect($host, false);
        }

        $working = array_keys(array_filter($attempts, fn ($a) => $a['ok']));

        return response()->json([
            'config' => $meta,
            'working' => $working,
            'attempts' => $attempts,
        ]);
    }

    /**
     * Tente une connexion avec la config DB effective, éventuellement avec
     * un hôte précis et sans DATABASE_URL.
     */
    private function tryConnect(?string $host, bool $useUrl): array
    {
        $originalUrl = config('database.connections.pgsql.url');
        $originalHost = config('database.connections.pgsql.host');

        if (! $useUrl) {
            config(['database.connections.pgsql.url' => null]);
        }
        if ($host !== null) {
            config(['database.connections.pgsql.host' => $host]);
        }
        DB::purge('pgsql');

        try {
            DB::connection('pgsql')->select('select 1');
            $result = ['ok' => true, 'error' => null];
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 200)];
        }

        config(['database.connections.pgsql.url' => $originalUrl]);
        config(['database.connections.pgsql.host' => $originalHost]);
        DB::purge('pgsql');

        return $result;
    }
}
