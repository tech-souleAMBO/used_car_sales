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
     * DIAGNOSTIC TEMORAIRE : teste une liste de noms d'hôte générés à partir
     * du DB_HOST configuré (aucune entrée utilisateur => pas de SSRF) et
     * renvoie lequel permet réellement de joindre PostgreSQL.
     *
     * Sert à retrouver le bon hostname Render (l'hôte interne ne se résout
     * que depuis l'intérieur du réseau Render). A supprimer une fois la base
     * rétablie.
     */
    public function probe(): JsonResponse
    {
        set_time_limit(45);

        $originalHost = (string) config('database.connections.pgsql.host');
        // "dpg-xxxx-a1.oregon-postgres.render.com" => stem "dpg-xxxx-a"
        $short = preg_replace('/\..*$/', '', $originalHost);
        $stem = preg_replace('/\d+$/', '', $short);

        $regions = ['oregon', 'ohio', 'virginia', 'frankfurt', 'singapore'];
        $hosts = [];
        foreach (['', '1', '2', '3'] as $n) {
            $candidate = $stem . $n;
            $hosts[] = $candidate; // hostname interne (sans domaine)
            foreach ($regions as $region) {
                $hosts[] = "{$candidate}.{$region}-postgres.render.com";
            }
        }
        $hosts = array_values(array_unique($hosts));

        $results = [];
        $tcpOk = [];

        // 1) Résolution DNS (rapide)
        foreach ($hosts as $host) {
            $ip = gethostbyname($host);
            $resolved = $ip !== $host;
            $results[$host] = ['dns' => $resolved ? $ip : null, 'tcp' => null, 'ok' => false, 'error' => null];
            if ($resolved) {
                $tcpOk[] = $host;
            }
        }

        // 2) TCP 5432 (borné à 4s) puis 3) authentification réelle
        foreach ($tcpOk as $host) {
            $errno = 0;
            $errstr = '';
            $socket = @fsockopen($host, 5432, $errno, $errstr, 4);
            if (! $socket) {
                $results[$host]['tcp'] = false;
                $results[$host]['error'] = mb_substr($errstr ?: 'echec tcp', 0, 120);
                continue;
            }
            fclose($socket);
            $results[$host]['tcp'] = true;

            config(['database.connections.pgsql.host' => $host]);
            DB::purge('pgsql');
            try {
                DB::connection('pgsql')->select('select 1');
                $results[$host]['ok'] = true;
            } catch (\Throwable $e) {
                $results[$host]['error'] = mb_substr($e->getMessage(), 0, 200);
            }
        }

        // Restauration de la config d'origine
        config(['database.connections.pgsql.host' => $originalHost]);
        DB::purge('pgsql');

        $working = array_keys(array_filter($results, fn ($r) => $r['ok']));

        return response()->json([
            'configured_host' => $originalHost,
            'working_hosts' => $working,
            'results' => $results,
        ]);
    }
}
