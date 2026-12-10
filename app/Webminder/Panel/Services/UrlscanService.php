<?php

namespace App\Webminder\Panel\Services;

use App\Webminder\Panel\Models\SitioWeb;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Revisión semanal de la portada de cada web con un navegador real de urlscan.io (escaneo privado).
 * Ve lo que se esconde de watchWP y de los administradores (el falso Cloudflare de cuneocalcio lo hacía)
 * y deja una captura para el aviso. Mismas reglas que en_portada() de caza-hackeos.
 */
class UrlscanService
{
    /** Peticiones que delatan el falso Cloudflare: cargador js-static.* o código leído de la blockchain de Binance (EtherHiding). */
    const DOMINIOS_MALOS = '/js-static\.|bsc-dataseed|data-seed-prebsc|bsc-testnet|bsc-rpc|bnb-testnet|bnbchain\.org|bsc\.publicnode|binance\.llamarpc|gabimaru\.live/i';
    const SPAM = '/casino|1xbet|mostbet|vavada|pin-?up|plinko|aviator|apuestas|viagra|cialis|kamagra|slot|gacor|togel|judi/i';
    const OCULTOS = '~<div[^>]*style=["\'][^"\']*position:\s*absolute;\s*left:\s*-\d{3,}px[^>]*>(?:(?!</div>).){0,800}?<a\s[^>]*href=[^>]*>(?:(?!</div>).){0,400}?(casino|slot|apuesta|bet|viagra|cialis|gacor|togel|poker|1xbet)~is';

    public static function activo(): bool
    {
        return (bool) config('services.urlscan.clave');
    }

    private static function api()
    {
        return Http::withHeaders(['API-Key' => config('services.urlscan.clave')])->timeout(60);
    }

    /** Lanza el escaneo privado; devuelve el uuid o null. */
    public static function escanear(string $url): ?string
    {
        $r = self::api()->post('https://urlscan.io/api/v1/scan/', ['url' => $url, 'visibility' => 'private']);

        return $r->successful() ? $r->json('uuid') : null;
    }

    /** Resultado, DOM y captura; null si aún no ha terminado. */
    public static function resultado(string $uuid): ?array
    {
        $r = self::api()->get("https://urlscan.io/api/v1/result/{$uuid}/");
        if (!$r->successful()) {
            return null;
        }
        $dom = self::api()->get("https://urlscan.io/dom/{$uuid}/");
        $captura = self::api()->get("https://urlscan.io/screenshots/{$uuid}.png");

        return ['res' => $r->json(), 'dom' => $dom->successful() ? $dom->body() : '', 'captura' => $captura->successful() ? $captura->body() : null];
    }

    /** Qué hackeo se ve en la portada abierta por urlscan, o null. */
    public static function hackeo(string $dominio, array $res, string $dom): ?string
    {
        $malos = array_values(array_filter($res['lists']['domains'] ?? [], fn ($d) => preg_match(self::DOMINIOS_MALOS, $d)));
        if ($malos) {
            return 'falso Cloudflare: la página llama a ' . implode(', ', array_slice($malos, 0, 3));
        }
        if ($motivo = CerrojoService::falsoCloudflare($dom)) {
            return "falso Cloudflare: {$motivo}";
        }
        $titulo = (string) ($res['page']['title'] ?? '');
        if (preg_match('/hacked\s*by|defaced|owned\s*by|h4ck3d/i', $titulo)) {
            return "defacement: el título es «{$titulo}»";
        }
        if (preg_match(self::OCULTOS, $dom)) {
            return 'enlaces de spam ocultos (fuera de la pantalla) en la portada';
        }
        $final = (string) ($res['page']['url'] ?? '');
        $destino = strtolower((string) parse_url($final, PHP_URL_HOST));
        $base = fn ($h) => implode('.', array_slice(explode('.', preg_replace('/^www\./', '', $h)), -2));
        if ($destino && $base($destino) !== $base(strtolower($dominio)) && (preg_match(self::SPAM, $titulo) || preg_match(self::SPAM, $final))) {
            return "redirige a los visitantes a {$destino} («{$titulo}»)";
        }

        return null;
    }

    /** Hasta $cuantas webs activas que llevan una semana sin revisar: escanea, espera el resultado y avisa si hay hackeo. */
    public static function revisar(int $cuantas = 7, int $esperaMax = 180): array
    {
        $hechas = [];
        $sitios = SitioWeb::where('activo', true)->get()
            ->filter(fn ($s) => Cache::get("watchwp-urlscan-{$s->id}", 0) < now()->subDays(7)->timestamp)
            ->sortBy(fn ($s) => Cache::get("watchwp-urlscan-{$s->id}", 0))->take($cuantas);
        foreach ($sitios as $sitio) {
            $uuid = self::escanear($sitio->url);
            Cache::forever("watchwp-urlscan-{$sitio->id}", now()->timestamp); // si urlscan no la escanea, se reintenta la semana que viene
            if (!$uuid) {
                continue;
            }
            $datos = null;
            for ($t = 0; $t < $esperaMax && !$datos; $t += 15) {
                sleep($t ? 15 : 0);
                $datos = self::resultado($uuid);
            }
            if (!$datos) {
                continue;
            }
            $host = (string) parse_url($sitio->url, PHP_URL_HOST);
            $hechas[$sitio->nombre] = $motivo = self::hackeo($host, $datos['res'], $datos['dom']);
            if ($motivo) {
                AvisosService::enviar("🚨 {$sitio->nombre}: urlscan ve un hackeo en la portada",
                    "Al abrir {$sitio->url} con un navegador de fuera (urlscan.io, escaneo privado) se ve: {$motivo}.\n\n"
                    . "Esta revisión ve lo que el malware esconde a watchWP y a los administradores conectados. "
                    . "Va adjunta la captura de lo que vio; el análisis completo (peticiones, scripts) está en https://urlscan.io/result/{$uuid}/ "
                    . "con la cuenta de urlscan.\n\n"
                    . 'Qué hacer: actualizar Cerrojo y pulsar «Limpiar» en watchWP; si sigue, buscar el código en snippets, el tema y los plugins nulled, '
                    . 'y cambiar las contraseñas de los administradores.',
                    null, $datos['captura'] ? ["{$host}-urlscan.png" => $datos['captura']] : []);
            }
        }

        return $hechas;
    }
}
