<?php

namespace App\Webminder\Panel\Services;

use App\Webminder\Panel\Models\SitioWeb;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * ¿Alguien marca la web como peligrosa? VirusTotal (antivirus y listas negras: lo de gbisterenergy con Sophos)
 * y Google Web Risk (lo que pone la pantalla roja de Chrome; la versión comercial de Safe Browsing).
 */
class ReputacionService
{
    /** Motores de VirusTotal que marcan el dominio como malicioso o sospechoso; null si no hay clave o falla. */
    public static function virustotal(string $dominio): ?array
    {
        if (!config('services.virustotal.clave')) {
            return null;
        }
        $r = Http::withHeaders(['x-apikey' => config('services.virustotal.clave')])->timeout(30)
            ->get('https://www.virustotal.com/api/v3/domains/' . $dominio);
        if (!$r->successful()) {
            return null;
        }
        $motores = [];
        foreach ($r->json('data.attributes.last_analysis_results', []) as $motor => $res) {
            if (in_array($res['category'] ?? '', ['malicious', 'suspicious'], true)) {
                $motores[] = "{$motor} ({$res['result']})";
            }
        }
        sort($motores);

        return $motores;
    }

    /** Amenazas de Google Web Risk para la URL (MALWARE, SOCIAL_ENGINEERING…); null si no hay clave o falla. */
    public static function webrisk(string $url): ?array
    {
        if (!config('services.webrisk.clave')) {
            return null;
        }
        $q = 'threatTypes=MALWARE&threatTypes=SOCIAL_ENGINEERING&threatTypes=UNWANTED_SOFTWARE&uri=' . urlencode($url)
            . '&key=' . urlencode(config('services.webrisk.clave'));
        $r = Http::timeout(30)->get("https://webrisk.googleapis.com/v1/uris:search?{$q}");

        return $r->successful() ? ($r->json('threat.threatTypes') ?? []) : null;
    }

    /** Revisa todas las webs activas; devuelve las líneas de aviso de lo que es NUEVO desde la última vez. */
    public static function revisar(int $pausaVirusTotal = 16): array
    {
        $avisos = [];
        foreach (SitioWeb::where('activo', true)->orderBy('nombre')->get() as $i => $sitio) {
            $dominio = preg_replace('/^www\./', '', strtolower((string) parse_url($sitio->url, PHP_URL_HOST)));
            if ($i && config('services.virustotal.clave')) {
                Sleep::for($pausaVirusTotal)->seconds(); // cuenta gratuita: 4 consultas por minuto
            }
            foreach (['VirusTotal' => self::virustotal($dominio), 'Google' => self::webrisk($sitio->url)] as $fuente => $marcas) {
                if ($marcas === null) {
                    continue; // sin clave o el servicio falló: no se toca lo apuntado
                }
                $clave = "watchwp-reputacion-{$fuente}-{$sitio->id}";
                $nuevas = array_values(array_diff($marcas, Cache::get($clave, [])));
                Cache::forever($clave, $marcas); // si deja de aparecer, se olvida y un regreso volverá a avisar
                if ($nuevas) {
                    $avisos[] = "{$sitio->nombre} ({$dominio}) — {$fuente}: " . implode(', ', $nuevas);
                }
            }
        }

        return $avisos;
    }
}
