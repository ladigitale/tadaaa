<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\ArtifactDocumentValidator;
use App\Service\ArtifactScriptsCatalog;
use PHPUnit\Framework\TestCase;

final class ArtifactDocumentValidatorTest extends TestCase
{
    private ArtifactDocumentValidator $validator;

    protected function setUp(): void
    {
        $catalog = [
            'safeHtmlTags' => ['div', 'span', 'p', 'a', 'img', 'template'],
            'components' => [
                ['name' => 'sonic-button'],
                ['name' => 'sonic-list'],
                ['name' => 'sonic-value'],
                ['name' => 'sonic-subscriber'],
                ['name' => 'sonic-action'],
                ['name' => 'sonic-badge'],
                ['name' => 'sonic-caption'],
                ['name' => 'sonic-shader'],
                ['name' => 'sonic-puppet'],
                ['name' => 'sonic-hand-tracker'],
                ['name' => 'sonic-face-tracker'],
                ['name' => 'sonic-pose-tracker'],
                ['name' => 'sonic-object-detector'],
                ['name' => 'sonic-segmenter'],
                ['name' => 'sonic-example-classifier'],
                ['name' => 'sonic-landmarks-overlay'],
                ['name' => 'sonic-3d'],
                ['name' => 'sonic-2d'],
                ['name' => 'sonic-sprite'],
                ['name' => 'sonic-stage'],
                ['name' => 'sonic-jsonata'],
                ['name' => 'sonic-hugging-face-infer'],
                ['name' => 'sonic-store'],
                ['name' => 'sonic-matrix'],
                ['name' => 'sonic-sound'],
                ['name' => 'sonic-sfx'],
                ['name' => 'sonic-patch'],
                ['name' => 'sonic-voice'],
                ['name' => 'sonic-osc'],
                ['name' => 'sonic-env'],
                ['name' => 'sonic-vca'],
                ['name' => 'sonic-sequencer'],
                ['name' => 'sonic-sampler'],
                ['name' => 'sonic-audio-analyser'],
                ['name' => 'sonic-mic'],
                ['name' => 'sonic-camera'],
                ['name' => 'sonic-video'],
                ['name' => 'sonic-media-start'],
                ['name' => 'sonic-audio-input'],
                ['name' => 'sonic-filter'],
                ['name' => 'sonic-audio-recorder'],
                ['name' => 'sonic-media-recorder'],
                ['name' => 'sonic-media-download'],
                ['name' => 'sonic-shader'],
                ['name' => 'sonic-midi'],
                ['name' => 'sonic-screen'],
                ['name' => 'sonic-bluetooth'],
                ['name' => 'sonic-label-printer'],
                ['name' => 'sonic-serial'],
                ['name' => 'sonic-grbl'],
                ['name' => 'sonic-nfc'],
                ['name' => 'sonic-hid'],
                ['name' => 'sonic-usb'],
                ['name' => 'sonic-xr'],
                ['name' => 'sonic-listen'],
                ['name' => 'sonic-gcode'],
                ['name' => 'sonic-grain'],
                ['name' => 'sonic-ladder'],
                ['name' => 'sonic-karplus'],
                ['name' => 'sonic-physics'],
                ['name' => 'sonic-body'],
                ['name' => 'sonic-joint'],
                ['name' => 'sonic-controller'],
                ['name' => 'sonic-animate'],
                ['name' => 'sonic-clock'],
                ['name' => 'sonic-timeline'],
                ['name' => 'sonic-p2p'],
                ['name' => 'sonic-fullscreen'],
                ['name' => 'sonic-pointer-lock'],
                ['name' => 'sonic-wake-lock'],
                ['name' => 'sonic-orientation'],
                ['name' => 'sonic-capabilities'],
            ],
        ];
        $scripts = [
            'maxScriptsPerDocument' => 4,
            'cdnAllowlist' => ['https://cdn.jsdelivr.net/'],
            'libraries' => [
                'chartjs' => [
                    'category' => 'charts',
                    'label' => 'Chart.js',
                    'src' => 'https://cdn.jsdelivr.net/npm/chart.js@4.4.8/dist/chart.umd.min.js',
                    'global' => 'Chart',
                ],
                'leaflet' => [
                    'category' => 'maps',
                    'label' => 'Leaflet',
                    'src' => 'https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js',
                    'css' => ['https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css'],
                    'global' => 'L',
                ],
            ],
        ];
        $dir = sys_get_temp_dir().'/artifacts-test-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/catalog.json', json_encode($catalog));
        file_put_contents($dir.'/sdui.schema.json', '{}');
        file_put_contents($dir.'/scripts-catalog.json', json_encode($scripts));
        $scriptsCatalog = new ArtifactScriptsCatalog($dir.'/scripts-catalog.json');
        $this->validator = new ArtifactDocumentValidator(
            $dir.'/catalog.json',
            $dir.'/sdui.schema.json',
            $scriptsCatalog,
            $catalog,
        );
    }

    public function testValidMinimalDocument(): void
    {
        $doc = $this->minimalDoc();
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));
    }

    public function testIoContract(): void
    {
        $doc = $this->minimalDoc();
        $doc['data'] = ['stores' => ['calc' => ['initial' => ['phase' => 'idle'], 'reducer' => '$state']]];
        $doc['io'] = [
            'modes' => ['headless'],
            'input' => ['schema' => ['type' => 'object', 'properties' => ['n' => ['type' => 'integer']]], 'store' => 'calc'],
            'output' => ['schema' => ['type' => 'integer'], 'from' => 'calc.n', 'when' => "phase='done'"],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        $doc['io']['output']['from'] = 'inconnu.n';
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertContains('/io/output/from', array_column($result['errors'], 'path'));
    }

    public function testPageFrame(): void
    {
        $doc = $this->minimalDoc();
        $doc['page'] = ['padding' => 'none', 'background' => '#06070a', 'nav' => 'none', 'ssr' => true];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        foreach ([['ssr' => 'oui'], ['ssr' => 1], ['padding' => 'huge'], ['background' => 'url(https://x.test/a.png)'], ['background' => 'red;color:blue'], ['margin' => 0], ['nav' => 'menu'], 'plein'] as $bad) {
            $doc['page'] = $bad;
            self::assertFalse($this->validator->validate($doc)['valid'], json_encode($bad));
        }
    }

    public function testRejectsUnknownComponent(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'][0]['tagName'] = 'evil-widget';
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('liste blanche', $result['errors'][0]['message']);
    }

    public function testSonicButtonTypeIsAColour(): void
    {
        $doc = $this->docWithNodes([['tagName' => 'sonic-button', 'attributes' => ['type' => 'button'], 'textContent' => 'OK']]);
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('pas le type HTML', $result['errors'][0]['message']);
        $ok = $this->docWithNodes([['tagName' => 'sonic-button', 'attributes' => ['type' => 'primary'], 'textContent' => 'OK']]);
        self::assertTrue($this->validator->validate($ok)['valid']);
    }

    public function testRejectsScriptTag(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'][0]['tagName'] = 'script';
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
    }

    public function testRejectsInnerHtml(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'][0]['innerHTML'] = '<b>x</b>';
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertTrue(
            (bool) array_filter($result['errors'], static fn (array $e): bool => str_contains($e['message'], 'innerHTML')),
        );
    }

    public function testRejectsJavascriptUrl(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'][0] = [
            'tagName' => 'a',
            'attributes' => ['href' => 'javascript:alert(1)'],
        ];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
    }

    public function testRejectsJsAssetArray(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['js'] = ['https://evil.example/x.js'];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
    }

    public function testRejectsBadDefaultView(): void
    {
        $doc = $this->minimalDoc();
        $doc['defaultView'] = 'missing';
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
    }

    public function testAcceptsWhitelistedScripts(): void
    {
        $doc = $this->minimalDoc();
        $doc['scripts'] = ['chartjs', 'leaflet'];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));
    }

    public function testRejectsUnknownScriptId(): void
    {
        $doc = $this->minimalDoc();
        $doc['scripts'] = ['evil-lib'];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertTrue(
            (bool) array_filter($result['errors'], static fn (array $e): bool => str_contains($e['message'], 'hors catalogue')),
        );
    }

    public function testAcceptsSonicShader(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'][0] = [
            'tagName' => 'sonic-shader',
            'attributes' => [
                'image' => 'void mainImage(out vec4 o, in vec2 p){o=vec4(0.2,0.4,0.8,1.0);}',
                'class' => 'w-full h-64',
            ],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));
    }

    public function testRejectsJavascriptInShaderAttr(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'][0] = [
            'tagName' => 'sonic-shader',
            'attributes' => ['image' => 'javascript:alert(1)'],
        ];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
    }

    public function testRejectsOversizedShader(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'][0] = [
            'tagName' => 'sonic-shader',
            'attributes' => ['image' => str_repeat('x', 33 * 1024)],
        ];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
    }

    public function testAcceptsSonic3dHttpsAllowlisted(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'][0] = [
            'tagName' => 'sonic-3d',
            'attributes' => ['src' => 'https://cdn.jsdelivr.net/gh/mrdoob/three.js@r180/examples/models/gltf/Duck/glTF/Duck.gltf'],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));
    }

    public function testAcceptsSonic3dEmbeddedGlb(): void
    {
        $glb = base64_encode('glTF'.str_repeat("\0", 60));
        foreach ([['glb' => $glb], ['src' => 'data:model/gltf-binary;base64,'.$glb]] as $attrs) {
            $doc = $this->minimalDoc();
            $doc['views'][0]['root']['nodes'][0] = [
                'tagName' => 'sonic-3d',
                'attributes' => $attrs + ['pick' => 'true', 'target' => 'jeu'],
            ];
            $result = $this->validator->validate($doc);
            self::assertTrue($result['valid'], json_encode($result['errors']));
        }
    }

    public function testRejectsSonic3dBadEmbeddedGlb(): void
    {
        foreach ([
            ['glb' => '!!!notbase64'],
            ['glb' => base64_encode('PNG not a glb at all')],
            ['glb' => str_repeat('A', ArtifactDocumentValidator::MAX_GLB_BASE64 + 4)],
            ['src' => 'data:text/html;base64,PHNjcmlwdD4='],
        ] as $attrs) {
            $doc = $this->minimalDoc();
            $doc['views'][0]['root']['nodes'][0] = ['tagName' => 'sonic-3d', 'attributes' => $attrs];
            self::assertFalse($this->validator->validate($doc)['valid'], json_encode(array_keys($attrs)));
        }
    }

    public function testAcceptsSonic3dAssetRefAndRejectsHttp(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'][0] = ['tagName' => 'sonic-3d', 'attributes' => ['src' => '@asset:nebuleuse.spz']];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        foreach (['http://exemple.org/a.spz', '@asset:../x.glb', 'javascript:alert(1)'] as $src) {
            $doc['views'][0]['root']['nodes'][0]['attributes']['src'] = $src;
            self::assertFalse($this->validator->validate($doc)['valid'], $src);
        }
    }

    public function testCatalogHas3dSceneRule(): void
    {
        self::assertContains('3d', ArtifactDocumentValidator::LONG_RULES);
        $payload = $this->validator->mcpCatalogPayload(true);
        self::assertStringContainsString('nodes', $payload['rules']['3d']);
        self::assertStringContainsString('pick-names', $payload['rules']['3d']);
    }

    public function testRejectsSonic3dHttp(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'][0] = [
            'tagName' => 'sonic-3d',
            'attributes' => ['src' => 'http://example.com/model.glb'],
        ];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function goodHuggingFaceModels(): iterable
    {
        yield 'raccourci depth-small' => ['depth-small'];
        yield 'raccourci zero-shot' => ['zero-shot'];
        yield 'org/nom' => ['Xenova/distilbert-base-uncased-finetuned-sst-2-english'];
        yield 'org/nom avec points' => ['onnx-community/whisper-tiny.en'];
        yield 'url du modèle' => ['https://huggingface.co/Xenova/depth-anything-small-hf'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('goodHuggingFaceModels')]
    public function testAcceptsHuggingFaceModel(string $model): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'][0] = [
            'tagName' => 'sonic-hugging-face-infer',
            'attributes' => [
                'model' => $model,
                'inputProvider' => 'text',
                'outputProvider' => 'out',
            ],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], $model.' : '.json_encode($result['errors']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badHuggingFaceModels(): iterable
    {
        yield 'autre domaine' => ['https://evil.example/Xenova/model'];
        yield 'domaine imitant le hub' => ['https://huggingface.co.evil.example/a/b'];
        yield 'chemin trop long' => ['a/b/c'];
        yield 'espace' => ['org/mon modele'];
        yield 'schéma javascript' => ['javascript:alert(1)'];
        yield 'nom seul inconnu' => ['gpt-4'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badHuggingFaceModels')]
    public function testRejectsBadHuggingFaceModel(string $model): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'][0] = [
            'tagName' => 'sonic-hugging-face-infer',
            'attributes' => ['model' => $model],
        ];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid'], $model);
    }

    public function testCatalogRulesListHuggingFaceAliases(): void
    {
        $rules = $this->validator->mcpCatalogPayload()['rules'];
        self::assertArrayHasKey('ia', $rules);
        self::assertStringContainsString('org/nom', $rules['ia']);
        foreach (array_keys(ArtifactDocumentValidator::HF_MODEL_ALIASES) as $alias) {
            self::assertStringContainsString($alias, $rules['ia']);
        }
    }

    public function testCatalogDocumentsDataProviderWiring(): void
    {
        $payload = $this->validator->mcpCatalogPayload(true, ['__none__'], null, false);
        self::assertArrayHasKey('donnees', $payload['rules']);
        foreach (['data.stores', 'data.transforms', 'dataProvider="nom"', 'sonic-action target=', 'sonic-value'] as $needle) {
            self::assertStringContainsString($needle, $payload['rules']['donnees']);
        }
        self::assertArrayHasKey('shader', $payload['rules']);
        foreach (['uParam0', 'param0', 'dataProvider="nom"', 'iTime'] as $needle) {
            self::assertStringContainsString($needle, $payload['rules']['shader']);
        }
        self::assertNotContains('shader', ArtifactDocumentValidator::LONG_RULES);
        // Règle courte : toujours présente dans le sommaire injecté dans le prompt de l'atelier.
        self::assertNotContains('donnees', ArtifactDocumentValidator::LONG_RULES);
        self::assertStringContainsString('donnees', $this->validator->catalogIndex());
    }

    public function testAcceptsSonicStoreAndMatrix(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'] = [
            [
                'tagName' => 'sonic-store',
                'attributes' => [
                    'id' => 'game',
                    'initial' => '{"score":0}',
                    'reducer' => '$merge([$state, {score: $state.score + 1}])',
                ],
            ],
            [
                'tagName' => 'sonic-matrix',
                'attributes' => ['dataProvider' => 'game', 'key' => 'grid'],
            ],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));
    }

    public function testAcceptsSonicSoundAndSfx(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'] = [
            [
                'tagName' => 'sonic-sound',
                'attributes' => [
                    'control' => 'game.sound',
                    'out-data-provider' => 'sfx',
                    'bank' => '{"sfx":{"coin":"coin"},"songs":{"theme":{"bpm":120,"instruments":{"kick":"kick"},"patterns":{"A":{"kick":"x . . ."}}}}}',
                ],
            ],
            [
                'tagName' => 'sonic-sfx',
                'attributes' => ['sound' => 'click', 'hover' => 'hover'],
                'nodes' => [['tagName' => 'sonic-button']],
            ],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));
    }

    public function testRejectsInvalidOrOversizedSoundBank(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'] = [['tagName' => 'sonic-sound', 'attributes' => ['bank' => '{"sfx":{"coin":']]];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('JSON invalide', $result['errors'][0]['message']);

        $big = json_encode(['sfx' => ['x' => ['wave' => 'sine', 'arp' => array_fill(0, 40000, 7)]]]);
        $doc['views'][0]['root']['nodes'] = [['tagName' => 'sonic-sound', 'attributes' => ['bank' => $big]]];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('bank trop volumineuse', $result['errors'][0]['message']);
    }

    public function testAcceptsAudioStack(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'] = [
            ['tagName' => 'sonic-patch', 'attributes' => ['id' => 'lead', 'preset' => 'synth/lead', 'params' => '{"cutoff":900}', 'events' => 'g.notes', 'trigger' => 'g.tick']],
            ['tagName' => 'sonic-patch', 'attributes' => ['id' => 'warm'], 'nodes' => [
                ['tagName' => 'sonic-voice', 'nodes' => [
                    ['tagName' => 'sonic-osc', 'attributes' => ['name' => 'o', 'wave' => 'sawtooth']],
                    ['tagName' => 'sonic-env', 'attributes' => ['name' => 'e']],
                    ['tagName' => 'sonic-vca', 'attributes' => ['gain' => 'e']],
                ]],
            ]],
            ['tagName' => 'sonic-sequencer', 'attributes' => ['id' => 'seq', 'pattern' => '{"lead":"c4 [e4 g4]","kit":{"kick":"x...x..."}}', 'store' => 'g']],
            ['tagName' => 'sonic-sampler', 'attributes' => ['id' => 'smp', 'samples' => '{"kick":"https://cdn.example.org/kick.wav","voix":{"ref":"rec.last"},"rel":"sons/a.wav"}']],
            ['tagName' => 'sonic-audio-analyser', 'attributes' => ['id' => 'spectre', 'source' => 'master']],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));
    }

    public function testRejectsUnsafeSamplesAndOversizedPattern(): void
    {
        foreach (['http://insecure.org/a.wav', 'data:audio/wav;base64,AAAA', 'javascript:alert(1)', 'blob:https://x/1'] as $url) {
            $doc = $this->minimalDoc();
            $doc['views'][0]['root']['nodes'] = [['tagName' => 'sonic-sampler', 'attributes' => ['samples' => json_encode(['a' => ['url' => $url]])]]];
            $result = $this->validator->validate($doc);
            self::assertFalse($result['valid'], $url);
        }
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'] = [['tagName' => 'sonic-sequencer', 'attributes' => ['pattern' => json_encode(['a' => str_repeat('x', 20000)])]]];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('pattern trop volumineux', $result['errors'][0]['message']);
        $doc['views'][0]['root']['nodes'] = [['tagName' => 'sonic-sequencer', 'attributes' => ['pattern' => '{"a":']]];
        self::assertFalse($this->validator->validate($doc)['valid']);
    }

    public function testAcceptsMediaWithCapabilities(): void
    {
        $doc = $this->minimalDoc();
        $doc['capabilities'] = ['camera', 'microphone'];
        $doc['views'][0]['root']['nodes'] = [
            ['tagName' => 'sonic-camera', 'attributes' => ['id' => 'cam', 'hidden-preview' => '', 'control' => 'g.cam', 'snapshot-provider' => 'gallery.channel0']],
            ['tagName' => 'sonic-mic', 'attributes' => ['id' => 'mic']],
            ['tagName' => 'sonic-video', 'attributes' => ['id' => 'clip', 'src' => 'https://cdn.jsdelivr.net/gh/a/b@1/clip.webm', 'audio-out' => 'master', 'control' => 'g.player']],
            ['tagName' => 'sonic-media-start', 'attributes' => ['for' => 'cam mic', 'label' => 'Activer']],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));
    }

    public function testRejectsMediaWithoutCapabilitiesOrUnsafeVideo(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'] = [['tagName' => 'sonic-camera', 'attributes' => ['id' => 'cam']]];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('"camera"', $result['errors'][0]['message']);

        $doc['capabilities'] = ['camera', 'gps'];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('Capacité inconnue', $result['errors'][0]['message']);

        $doc['capabilities'] = 'camera';
        self::assertFalse($this->validator->validate($doc)['valid']);

        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'] = [['tagName' => 'sonic-video', 'attributes' => ['src' => 'http://insecure.org/a.webm']]];
        self::assertFalse($this->validator->validate($doc)['valid']);

        $doc = $this->minimalDoc();
        $doc['capabilities'] = ['microphone'];
        $doc['views'][0]['root']['nodes'] = array_fill(0, 3, ['tagName' => 'sonic-mic']);
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('Trop de sonic-mic', $result['errors'][0]['message']);
    }

    public function testAcceptsHandTrackerWithMlCapability(): void
    {
        $doc = $this->minimalDoc();
        $doc['capabilities'] = ['camera', ['ml' => ['https://models.example.org/hands/', 'https://huggingface.co/']]];
        $doc['views'][0]['root']['nodes'] = [
            ['tagName' => 'sonic-camera', 'attributes' => ['id' => 'cam']],
            ['tagName' => 'sonic-hand-tracker', 'attributes' => ['id' => 'hand', 'for' => 'cam', 'map' => 'cents=right.x*3600']],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));
    }

    public function testAcceptsVisionComponentsAndLimitsEachTracker(): void
    {
        $doc = $this->minimalDoc();
        $doc['capabilities'] = ['camera'];
        $doc['views'][0]['root']['nodes'] = [
            ['tagName' => 'sonic-camera', 'attributes' => ['id' => 'cam']],
            ['tagName' => 'sonic-hand-tracker', 'attributes' => ['id' => 'hand', 'for' => 'cam']],
            ['tagName' => 'sonic-face-tracker', 'attributes' => ['id' => 'face', 'for' => 'cam']],
            ['tagName' => 'sonic-pose-tracker', 'attributes' => ['id' => 'body', 'for' => 'cam']],
            ['tagName' => 'sonic-object-detector', 'attributes' => ['id' => 'obj', 'for' => 'cam']],
            ['tagName' => 'sonic-segmenter', 'attributes' => ['id' => 'seg', 'for' => 'cam']],
            ['tagName' => 'sonic-example-classifier', 'attributes' => ['source' => 'hand', 'control' => 'learn']],
            ['tagName' => 'sonic-landmarks-overlay', 'attributes' => ['source' => 'hand', 'background' => 'cam']],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        foreach (['sonic-face-tracker', 'sonic-pose-tracker', 'sonic-object-detector', 'sonic-segmenter'] as $tag) {
            $doc['views'][0]['root']['nodes'] = [
                ['tagName' => 'sonic-camera', 'attributes' => ['id' => 'cam']],
                ['tagName' => $tag, 'attributes' => ['for' => 'cam']],
                ['tagName' => $tag, 'attributes' => ['for' => 'cam']],
            ];
            $result = $this->validator->validate($doc);
            self::assertFalse($result['valid'], $tag);
            self::assertStringContainsString('Trop de '.$tag, $result['errors'][0]['message']);
        }
    }

    public function testSonicPuppetLimitedToOnePerDocument(): void
    {
        $puppet = ['tagName' => 'sonic-puppet', 'attributes' => ['source' => '#personne', 'pose' => 'pose', 'nodes-out' => 'rig']];
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'] = [$puppet];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        $doc['views'][0]['root']['nodes'] = [$puppet, $puppet];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('Trop de sonic-puppet', $result['errors'][0]['message']);
    }

    public function testRejectsInvalidMlCapabilityAndSecondTracker(): void
    {
        $doc = $this->minimalDoc();
        $doc['capabilities'] = ['camera'];
        $doc['views'][0]['root']['nodes'] = [
            ['tagName' => 'sonic-camera', 'attributes' => ['id' => 'cam']],
            ['tagName' => 'sonic-hand-tracker', 'attributes' => ['for' => 'cam']],
            ['tagName' => 'sonic-hand-tracker', 'attributes' => ['for' => 'cam']],
        ];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('Trop de sonic-hand-tracker', $result['errors'][0]['message']);

        $bad = [
            [['ml' => ['http://models.example.org/']]],
            [['ml' => ['https://localhost/']]],
            [['ml' => ['https://127.0.0.1/m']]],
            [['ml' => ['https://u:p@models.example.org/']]],
            [['ml' => ['https://models.example.org/?a=1']]],
            [['ml' => ['https://models.example.org/#f']]],
            [['ml' => []]],
            [['ml' => array_fill(0, 9, 'https://models.example.org/')]],
            [['ml' => 'https://models.example.org/']],
            [['ml' => ['https://models.example.org/'], 'x' => 1]],
            [['ml' => ['https://a.example.org/']], ['ml' => ['https://b.example.org/']]],
        ];
        foreach ($bad as $caps) {
            $doc = $this->minimalDoc();
            $doc['capabilities'] = $caps;
            $doc['views'][0]['root']['nodes'] = [['tagName' => 'div']];
            self::assertFalse($this->validator->validate($doc)['valid'], json_encode($caps));
        }
    }

    public function testAcceptsRecordingAndExport(): void
    {
        $doc = $this->minimalDoc();
        $doc['capabilities'] = ['microphone'];
        $doc['views'][0]['root']['nodes'] = [
            ['tagName' => 'sonic-mic', 'attributes' => ['id' => 'mic']],
            ['tagName' => 'sonic-patch', 'attributes' => ['id' => 'clean', 'output' => 'none'], 'nodes' => [
                ['tagName' => 'sonic-audio-input', 'attributes' => ['name' => 'voix', 'source' => '#mic']],
                ['tagName' => 'sonic-filter', 'attributes' => ['type' => 'highpass', 'freq-hz' => '110']],
            ]],
            ['tagName' => 'sonic-audio-recorder', 'attributes' => ['id' => 'rec', 'source' => '#clean', 'control' => 'p.rec', 'max-s' => '6']],
            ['tagName' => 'sonic-sampler', 'attributes' => ['id' => 'pads', 'samples' => '{"A":{"ref":"takes.A"}}', 'events' => 'p.notes', 'trigger' => 'p.tick']],
            ['tagName' => 'sonic-media-recorder', 'attributes' => ['id' => 'export', 'video-source' => '#viz', 'audio-source' => 'master', 'control' => 'p.export']],
            ['tagName' => 'sonic-media-download', 'attributes' => ['source' => 'exportState.last', 'filename' => 'creation']],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        $doc['views'][0]['root']['nodes'] = array_fill(0, 3, ['tagName' => 'sonic-media-recorder', 'attributes' => ['video-source' => '#viz']]);
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('Trop de sonic-media-recorder', $result['errors'][0]['message']);
    }

    public function testMidiAndScreenNeedCapabilities(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'] = [
            ['tagName' => 'sonic-midi', 'attributes' => ['id' => 'midi', 'mpe' => '', 'target' => '#voix', 'output' => 'digitone', 'clock-out' => '#seq']],
            ['tagName' => 'sonic-screen', 'attributes' => ['id' => 'screen', 'hidden-preview' => '']],
            ['tagName' => 'sonic-media-start', 'attributes' => ['for' => 'midi screen']],
        ];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        $messages = implode(' | ', array_column($result['errors'], 'message'));
        self::assertStringContainsString('"midi"', $messages);
        self::assertStringContainsString('"screen"', $messages);

        $doc['capabilities'] = ['midi', 'screen'];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        $doc['views'][0]['root']['nodes'] = array_fill(0, 2, ['tagName' => 'sonic-screen']);
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('Trop de sonic-screen', $result['errors'][0]['message']);
    }

    public function testHardwareAndXrNeedCapabilities(): void
    {
        foreach (['sonic-nfc' => 'nfc', 'sonic-hid' => 'hid', 'sonic-usb' => 'usb', 'sonic-xr' => 'xr', 'sonic-listen' => 'microphone'] as $tag => $cap) {
            $doc = $this->minimalDoc();
            $doc['views'][0]['root']['nodes'] = [['tagName' => $tag, 'attributes' => ['id' => 'x', 'for' => 'b']]];
            $result = $this->validator->validate($doc);
            self::assertFalse($result['valid'], $tag);
            self::assertStringContainsString('"'.$cap.'"', implode(' | ', array_column($result['errors'], 'message')), $tag);

            $doc['capabilities'] = [$cap];
            $result = $this->validator->validate($doc);
            self::assertTrue($result['valid'], $tag.' '.json_encode($result['errors']));
        }

        $doc = $this->minimalDoc();
        $doc['capabilities'] = ['xr'];
        $doc['views'][0]['root']['nodes'] = array_fill(0, 2, ['tagName' => 'sonic-xr', 'attributes' => ['target' => 'scene']]);
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('Trop de sonic-xr', $result['errors'][0]['message']);
    }

    public function testSerialNeedsCapability(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'] = [
            ['tagName' => 'sonic-serial', 'attributes' => ['id' => 'port', 'profile' => 'ch340', 'for' => 'connecter']],
            ['tagName' => 'sonic-gcode', 'attributes' => ['id' => 'prog', 'source' => '#dessin', 'width-mm' => '60', 'power' => '25']],
            ['tagName' => 'sonic-grbl', 'attributes' => ['id' => 'laser', 'transport' => '#port', 'source' => '#prog', 'machine' => 'atomstack-a5-pro']],
        ];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('"serial"', implode(' | ', array_column($result['errors'], 'message')));

        $doc['capabilities'] = ['serial'];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        $doc['views'][0]['root']['nodes'][] = ['tagName' => 'sonic-grbl', 'attributes' => ['transport' => '#port']];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('Trop de sonic-grbl', $result['errors'][0]['message']);

        $payload = $this->validator->mcpCatalogPayload(true, ['__none__'], ['laser'], false);
        self::assertContains('laser', ArtifactDocumentValidator::LONG_RULES);
        self::assertStringContainsString('sonic-grbl', $payload['rules']['laser']);
        self::assertStringContainsString('capabilities', $payload['rules']['laser']);
    }

    public function testBluetoothNeedsCapability(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'] = [
            ['tagName' => 'sonic-bluetooth', 'attributes' => ['id' => 'bt', 'profile' => 'luck', 'for' => 'connecter']],
            ['tagName' => 'sonic-label-printer', 'attributes' => ['id' => 'imp', 'transport' => '#bt', 'source' => '#dessin', 'label-mm' => '30x12', 'show-preview' => '']],
        ];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('"bluetooth"', implode(' | ', array_column($result['errors'], 'message')));

        $doc['capabilities'] = ['bluetooth'];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        $doc['views'][0]['root']['nodes'] = array_fill(0, 3, ['tagName' => 'sonic-bluetooth', 'attributes' => ['profile' => 'luck']]);
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('Trop de sonic-bluetooth', $result['errors'][0]['message']);

        $payload = $this->validator->mcpCatalogPayload(true, ['__none__'], ['bluetooth'], false);
        self::assertContains('bluetooth', ArtifactDocumentValidator::LONG_RULES);
        self::assertStringContainsString('sonic-label-printer', $payload['rules']['bluetooth']);
        self::assertStringContainsString('capabilities', $payload['rules']['bluetooth']);
    }

    public function testGrainSampleUrls(): void
    {
        $doc = $this->minimalDoc();
        $grain = fn (string $sample) => ['tagName' => 'sonic-patch', 'attributes' => ['id' => 'p'], 'nodes' => [
            ['tagName' => 'sonic-voice', 'nodes' => [['tagName' => 'sonic-grain', 'attributes' => ['sample' => $sample]], ['tagName' => 'sonic-karplus']]],
            ['tagName' => 'sonic-ladder', 'attributes' => ['freq-hz' => '800', 'res' => '0.9']],
        ]];
        foreach (['takes.voix', 'https://cdn.jsdelivr.net/gh/a/b@1/clip.webm', './son.wav'] as $ok) {
            $doc['views'][0]['root']['nodes'] = [$grain($ok)];
            $result = $this->validator->validate($doc);
            self::assertTrue($result['valid'], $ok.' '.json_encode($result['errors']));
        }
        foreach (['http://insecure.org/a.wav', 'data:audio/wav;base64,AAAA', 'javascript:alert(1)'] as $bad) {
            $doc['views'][0]['root']['nodes'] = [$grain($bad)];
            self::assertFalse($this->validator->validate($doc)['valid'], $bad);
        }
    }

    public function testPhysicsAndController(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'] = [
            ['tagName' => 'sonic-physics', 'attributes' => ['id' => 'world', 'gravity' => '0 0', 'bounds' => 'box', 'store' => 'jeu', 'bodies' => 'jeu.bricks', 'input' => 'jeu.input'], 'nodes' => [
                ['tagName' => 'sonic-body', 'attributes' => ['name' => 'paddle', 'type' => 'kinematic', 'shape' => 'polygon', 'points' => '-60,7 60,7 60,-1 -60,-1', 'clamp-x' => '62 738']],
                ['tagName' => 'sonic-body', 'attributes' => ['name' => 'ball', 'shape' => 'circle', 'r' => '8', 'bullet' => '']],
                ['tagName' => 'sonic-joint', 'attributes' => ['type' => 'revolute', 'a' => 'ground', 'b' => 'ball', 'at' => '400 200']],
            ]],
            ['tagName' => 'sonic-controller', 'attributes' => ['id' => 'pad', 'store' => 'jeu', 'analog-action' => 'stick', 'keymap' => '{"a":"launch"}']],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        $doc['views'][0]['root']['nodes'] = array_fill(0, 5, ['tagName' => 'sonic-physics']);
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('Trop de sonic-physics', $result['errors'][0]['message']);

        $doc['views'][0]['root']['nodes'] = [['tagName' => 'sonic-controller', 'attributes' => ['keymap' => '{pas du json']]];
        self::assertFalse($this->validator->validate($doc)['valid']);
    }

    public function testCatalogPayloadExplainsSound(): void
    {
        $payload = $this->validator->mcpCatalogPayload(true);
        self::assertArrayHasKey('son', $payload['rules']);
        self::assertStringContainsString('play:{nom: compteur', $payload['rules']['son']);
        self::assertArrayHasKey('audio', $payload['rules']);
        self::assertStringContainsString('sonic-audio-recorder', $payload['rules']['audio']);
        self::assertStringContainsString('sonic-media-download', $payload['rules']['media']);
        self::assertStringContainsString('sonic-midi', $payload['rules']['audio']);
        self::assertStringContainsString('sonic-grain', $payload['rules']['audio']);
        self::assertStringContainsString('sonic-physics', $payload['rules']['physique']);
        self::assertStringContainsString('sonic-controller', $payload['rules']['physique']);
        self::assertStringContainsString('sonic-screen', $payload['rules']['media']);
        self::assertStringContainsString('sonic-sequencer', $payload['rules']['audio']);
        self::assertArrayHasKey('media', $payload['rules']);
        self::assertStringContainsString('capabilities', $payload['rules']['media']);
    }

    public function testCompactCatalogPayloadIsSmall(): void
    {
        // Un agent qui filtre les règles longues (rules=[...]) ne reçoit que le catalogue et les règles courtes.
        $filtered = $this->validator->mcpCatalogPayload(true, null, ['__none__'], false);
        $encodedFiltered = json_encode($filtered, JSON_UNESCAPED_UNICODE);
        self::assertNotFalse($encodedFiltered);
        self::assertLessThan(14_500, strlen($encodedFiltered));

        // Sans filtre : toutes les règles longues (a2ui, son, audio, media, physique, 3d, 2d, procgen, monde, monde2d, animation,
        // mobilier, appareil, salons, ia, collecte). Plafond large, pour repérer une dérive de taille (environ 101 400 octets
        // mi-novembre 2026, puis environ 16 000 de plus avec les prefabs, la pose, l'espace, les collisions et le mobilier ;
        // environ 135 500 le 17 novembre 2026 avec les règles « monde » suivantes, 136 700 avec le post-traitement de procgen, 140 600 avec les prairies et la physique de procgen, 141 900 avec les tissus de procgen, 142 100 avec les finis texturés de procgen, 143 000 avec les particules de procgen, 143 700 avec les ambiances et le rendu soigné de procgen, 144 500 avec le monde infini de procgen, environ 146 200 avec les émetteurs de procgen, 146 400 avec les retouches de calques de procgen (moves, remove), environ 147 700 avec les parties et états de procgen, 148 400 avec la conduite de procgen ; plafond relevé à 150 000 ; 150 400 avec les liens entre runs, 151 400 avec le lien « regarder », le QR code et l’appairage ; plafond relevé à 156 000 ; environ 152 600 avec la géolocalisation et l’ancrage sur le réel ; environ 162 100 avec le contrôle avant gravure du laser ; plafond relevé à 166 000 ; environ 166 200 avec l’image de page ; plafond relevé à 170 000 ; environ 170 200 avec la voix, WebXR, l’export vidéo, NFC / HID / USB et les graphes ; plafond relevé à 176 000 ; environ 176 500 avec les statistiques d’usage et les messages des visiteurs ; plafond relevé à 178 000 ; environ 181 400 avec les requêtes SQL et les objets 3D à imprimer ; plafond relevé à 184 000 ; environ 184 800 avec les partitions ; plafond relevé à 188 000 ; environ 188 200 avec la reconstruction photogrammétrique et l’entraînement de splats ; plafond relevé à 194 000).
        $payload = $this->validator->mcpCatalogPayload(true);
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE);
        self::assertNotFalse($encoded);
        self::assertLessThan(194_000, strlen($encoded));
        self::assertArrayHasKey('commonProps', $payload['catalog']);
    }

    public function testSkillsAreServedOnDemandOnly(): void
    {
        $dir = \dirname(__DIR__, 2).'/config/artifacts';
        $validator = new ArtifactDocumentValidator(
            $dir.'/catalog.json',
            $dir.'/sdui.schema.json',
            new \App\Service\ArtifactScriptsCatalog($dir.'/scripts-catalog.json'),
            [],
        );

        // Jamais par défaut (le plafond de taille du catalogue ne bouge pas).
        self::assertArrayNotHasKey('skills', $validator->mcpCatalogPayload(true, ['__none__'], null, false));
        self::assertArrayNotHasKey('skills', $validator->mcpCatalogPayload(true, ['__none__'], ['listes'], false));

        // Sur demande : le corps Markdown, sans l'en-tête.
        $payload = $validator->mcpCatalogPayload(true, ['__none__'], ['design', 'multivue'], false);
        self::assertSame(['design', 'multivue'], array_keys($payload['skills']));
        self::assertStringNotContainsString('---', substr($payload['skills']['design'], 0, 4));
        self::assertStringContainsString('visA', $payload['skills']['multivue']);

        // Fondations + un archétype, dans l'ordre demandé.
        $payload = $validator->mcpCatalogPayload(true, ['__none__'], ['design', 'jeu'], false);
        self::assertSame(['design', 'jeu'], array_keys($payload['skills']));
        self::assertStringContainsString('budgetMs', $payload['skills']['jeu']);
        self::assertStringContainsString('--sc-input-bg', $payload['skills']['design']);

        // Le sommaire du prompt de l'atelier les annonce, avec leur description.
        $index = $validator->catalogIndex();
        foreach (ArtifactDocumentValidator::SKILLS as $name) {
            self::assertStringContainsString($name.' (', $index);
        }
        self::assertCount(\count(ArtifactDocumentValidator::SKILLS), $validator->skills());
    }

    public function testShippedCatalogMatchesTheViewer(): void
    {
        $dir = \dirname(__DIR__, 2).'/config/artifacts';
        $validator = new ArtifactDocumentValidator(
            $dir.'/catalog.json',
            $dir.'/sdui.schema.json',
            new \App\Service\ArtifactScriptsCatalog($dir.'/scripts-catalog.json'),
        );
        self::assertStringStartsWith('7.', $validator->concordeVersion());
        foreach (['sonic-button', 'sonic-alert', 'sonic-radio', 'sonic-switch', 'sonic-store', 'sonic-sound', 'sonic-physics', 'div',
            // Derniers addons de la creative-stack : le catalogue livré doit les connaître (sinon le validateur les refuse).
            'sonic-animate', 'sonic-clock', 'sonic-timeline', 'sonic-p2p', 'sonic-fullscreen', 'sonic-pointer-lock', 'sonic-wake-lock', 'sonic-orientation', 'sonic-capabilities', 'sonic-still', 'sonic-file-open', 'sonic-tape', 'sonic-plot', 'sonic-vector-op', 'sonic-vector-library', 'sonic-vectorize', 'sonic-blobs', 'sonic-ocr', 'sonic-ragdoll', 'sonic-sketch', 'sonic-train', 'sonic-predict', 'sonic-scroll', 'sonic-cursor', 'sonic-split-text', 'sonic-segment-anything', 'sonic-paint', 'sonic-palette', 'sonic-markdown', 'sonic-sql', 'sonic-solid', 'sonic-video-frames'] as $tag) {
            self::assertContains($tag, $validator->allowedTags(), $tag);
        }
        self::assertFalse(\in_array('sonic-example', $validator->allowedTags(), true));

        $full = $validator->mcpCatalogPayload(false, ['sonic-alert']);
        $alert = $full['catalog']['components'][0]['props']['status'];
        self::assertSame(['default', 'info', 'success', 'warning', 'error'], $alert['values']);
        self::assertArrayHasKey('default', $alert);

        $compact = $validator->mcpCatalogPayload(true, ['sonic-alert']);
        self::assertSame(['type' => 'string', 'values' => ['default', 'info', 'success', 'warning', 'error']], $compact['catalog']['components'][0]['props']['status']);
        self::assertSame($validator->concordeVersion(), $compact['catalog']['concordeVersion']);

        // Appel ciblé (agent) : composants, règles et exemples à la demande.
        $targeted = $validator->mcpCatalogPayload(true, ['sonic-button'], ['a2ui'], false);
        self::assertCount(1, $targeted['catalog']['components']);
        self::assertArrayHasKey('a2ui', $targeted['rules']);
        self::assertArrayHasKey('interdit', $targeted['rules']);
        self::assertFalse(isset($targeted['rules']['audio']) || isset($targeted['examples']) || isset($targeted['scripts']));
        // 20 200 : la règle « page » décrit aussi `ssr` (rendu serveur de la page publique) ; 20 400 avec sonic-score dans l’index des composants ; 20 500 avec sonic-video-frames ; 20 700 avec les prises et macros du synthé modulaire.
        self::assertLessThan(20_700, \strlen((string) json_encode($targeted)));
        $full = $validator->mcpCatalogPayload(true);
        self::assertArrayHasKey('audio', $full['rules']);
        self::assertArrayHasKey('examples', $full);

        // Sommaire pour le prompt système : tous les composants et les thèmes de règles (~2,5k tokens).
        $index = $validator->catalogIndex();
        // ~18 600 avec les composants voix, XR, export vidéo, NFC / HID / USB et graphes (novembre 2026).
        self::assertLessThan(19_500, \strlen($index));
        foreach (['sonic-button', 'sonic-store', 'sonic-physics', 'a2ui', 'chartjs', 'div', 'addon animation', 'addon device', 'addon p2p', 'addon bluetooth', 'animation, appareil, bluetooth, salons'] as $needle) {
            self::assertStringContainsString($needle, $index);
        }
    }

    public function testAcceptsIntakeSourceAndSink(): void
    {
        $doc = $this->minimalDoc();
        $doc['data'] = [
            'sources' => ['scores' => ['collection' => 'scores', 'publicRead' => false, 'refresh' => 15, 'intake' => [
                'fields' => [
                    'name' => ['type' => 'string', 'max' => 20, 'required' => true],
                    'score' => ['type' => 'integer', 'min' => 0, 'max' => 9999, 'required' => true],
                ],
                'maxRecords' => 40,
            ]]],
            'sinks' => ['scores' => ['collection' => 'scores', 'from' => 'game.outbox', 'merge' => ['name' => 'eleve.name'], 'ack' => 'game']],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));
    }

    public function testApiSource(): void
    {
        $doc = $this->minimalDoc();
        $doc['data'] = ['sources' => ['meteo' => [
            'api' => 'open-meteo', 'endpoint' => 'forecast',
            'params' => ['current' => 'temperature_2m'],
            'vary' => ['latitude' => 'geo.lat', 'longitude' => 'geo.lon'],
            'key' => 'current', 'refresh' => 600,
        ]]];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        $bad = $doc;
        $bad['data']['sources']['meteo']['refresh'] = 10;
        $bad['data']['sources']['meteo']['key'] = '../x';
        $bad['data']['sources']['quoi'] = ['api' => 'evil', 'endpoint' => 'x'];
        $paths = array_column($this->validator->validate($bad)['errors'], 'path');
        self::assertContains('/data/sources/meteo/refresh', $paths);
        self::assertContains('/data/sources/meteo/key', $paths);
        self::assertContains('/data/sources/quoi', $paths);
    }

    public function testPersistAndHistorySkip(): void
    {
        $doc = $this->minimalDoc();
        $doc['data'] = [
            'stores' => ['chambre' => ['reducer' => '$s', 'initial' => [], 'historySkip' => 'select,hover']],
            'transforms' => ['piece' => ['jsonata' => '{}']],
            'persist' => ['providers' => ['chambre', 'piece'], 'version' => 1],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        $doc['data']['stores']['chambre']['historySkip'] = 'select; drop';
        $doc['data']['persist'] = ['providers' => ['chambre', 'fantome'], 'version' => -1];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        $paths = array_column($result['errors'], 'path');
        self::assertContains('/data/stores/chambre/historySkip', $paths);
        self::assertContains('/data/persist/providers/1', $paths);
        self::assertContains('/data/persist/version', $paths);
    }

    public function testOnlinePersistAndMaxStateBytes(): void
    {
        $doc = $this->minimalDoc();
        $doc['data'] = [
            'stores' => ['chambre' => ['reducer' => '$s', 'initial' => [], 'maxStateBytes' => 1228800]],
            'transforms' => ['sauvegarde' => ['jsonata' => '{}']],
            'persist' => ['providers' => ['chambre'], 'version' => 2, 'online' => true, 'status' => 'sauvegarde'],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        $doc['data']['stores']['chambre']['maxStateBytes'] = 5_000_000;
        $doc['data']['persist']['online'] = 'oui';
        $doc['data']['persist']['status'] = '1 mauvais';
        $result = $this->validator->validate($doc);
        $paths = array_column($result['errors'], 'path');
        self::assertContains('/data/stores/chambre/maxStateBytes', $paths);
        self::assertContains('/data/persist/online', $paths);
        self::assertContains('/data/persist/status', $paths);
    }

    public function testRejectsSinkWithoutIntakeAndBadIntake(): void
    {
        $doc = $this->minimalDoc();
        $doc['data'] = [
            'sources' => [
                'votes' => ['collection' => 'votes'],
                'open' => ['collection' => 'open', 'writeMode' => 'intake', 'intake' => ['fields' => ['msg' => ['type' => 'string']]]],
            ],
            'sinks' => ['s' => ['collection' => 'votes', 'from' => 'nope']],
        ];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        $paths = array_column($result['errors'], 'path');
        self::assertContains('/data/sources/open/writeMode', $paths);
        self::assertContains('/data/sources/open/intake', $paths);
        self::assertContains('/data/sinks/s/collection', $paths);
        self::assertContains('/data/sinks/s/from', $paths);
    }

    public function testValidatesStatsTrackAndMessages(): void
    {
        $doc = $this->minimalDoc();
        $doc['data'] = [
            'stats' => ['track' => ['niveau' => 'game.depth', 'fin' => 'hud.endKind', '2e-tour' => 'jeu:a.b-c']],
            'messages' => ['enabled' => true, 'label' => 'Écrire à l’autrice'],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        $doc['data'] = [
            'stats' => ['track' => ['Niveau' => 'game.depth', 'fin' => 'hud..endKind', 'x' => 12], 'autre' => true],
            'messages' => ['enabled' => 'oui', 'label' => str_repeat('a', 41), 'mail' => 'x@y.z'],
        ];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        $paths = array_column($result['errors'], 'path');
        self::assertContains('/data/stats/track/Niveau', $paths);
        self::assertContains('/data/stats/track/fin', $paths);
        self::assertContains('/data/stats/track/x', $paths);
        self::assertContains('/data/stats/autre', $paths);
        self::assertContains('/data/messages/enabled', $paths);
        self::assertContains('/data/messages/label', $paths);
        self::assertContains('/data/messages/mail', $paths);

        $doc['data'] = ['stats' => ['track' => array_fill_keys(array_map(static fn (int $i): string => 'n'.$i, range(1, 11)), 'a.b')]];
        $result = $this->validator->validate($doc);
        self::assertContains('/data/stats/track', array_column($result['errors'], 'path'));

        $doc['data'] = ['stats' => ['track' => ['long' => 'a'.str_repeat('.b', 64)]], 'messages' => ['label' => 'Bonjour']];
        $paths = array_column($this->validator->validate($doc)['errors'], 'path');
        self::assertContains('/data/stats/track/long', $paths);
        self::assertContains('/data/messages/enabled', $paths);
    }

    public function testValidatesPlaces(): void
    {
        $doc = $this->minimalDoc();
        $doc['data'] = ['places' => [
            'balises' => ['near' => 'geo', 'radius' => 300, 'fetch' => 6, 'from' => 'b.outbox', 'ack' => 'b'],
            'bad' => ['radius' => 3, 'foo' => 1, 'maxBytes' => 999999],
            'carte' => ['collection' => 'balises', 'area' => 'carteState'],
            'orpheline' => ['collection' => 'absente'],
        ]];
        $paths = array_column($this->validator->validate($doc)['errors'], 'path');
        self::assertNotContains('/data/places/balises/radius', $paths);
        self::assertContains('/data/places/bad/radius', $paths);
        self::assertContains('/data/places/bad/foo', $paths);
        self::assertContains('/data/places/bad/maxBytes', $paths);
        self::assertNotContains('/data/places/carte/collection', $paths);
        self::assertContains('/data/places/orpheline/collection', $paths);
    }

    /** @return array<string, mixed> */
    public function testAcceptsA2uiView(): void
    {
        $result = $this->validator->validate($this->a2uiDoc());
        self::assertTrue($result['valid'], json_encode($result['errors']));
    }

    public function testRejectsRootAndA2uiTogether(): void
    {
        $doc = $this->a2uiDoc();
        $doc['views'][0]['root'] = ['nodes' => []];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('exclusifs', $result['errors'][0]['message']);
    }

    public function testRejectsUnsupportedA2uiComponent(): void
    {
        $doc = $this->a2uiDoc();
        $doc['views'][0]['a2ui'][1]['updateComponents']['components'][] = ['id' => 's', 'component' => 'Video', 'url' => 'https://example.com/v.mp4'];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('non pris en charge : Video', $result['errors'][0]['message']);
    }

    public function testRejectsA2uiFunctionCalls(): void
    {
        $doc = $this->a2uiDoc();
        $doc['views'][0]['a2ui'][1]['updateComponents']['components'][0]['text'] = ['call' => 'formatString', 'args' => []];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('call', $result['errors'][0]['message']);
    }

    public function testAcceptsA2uiTemplateLists(): void
    {
        $doc = $this->a2uiDoc();
        $doc['views'][0]['a2ui'][1]['updateComponents']['components'][2]['children'] = ['path' => '/items', 'componentId' => 'item'];
        $doc['views'][0]['a2ui'][1]['updateComponents']['components'][] = ['id' => 'item', 'component' => 'Text', 'text' => ['path' => 'name']];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        $doc['views'][0]['a2ui'][1]['updateComponents']['components'][2]['children'] = ['path' => '/items', 'componentId' => 'item', 'x' => 1];
        self::assertFalse($this->validator->validate($doc)['valid']);

        $doc = $this->a2uiDoc();
        $doc['views'][0]['a2ui'][2]['updateDataModel']['path'] = 'relative';
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('absolu', $result['errors'][0]['message']);
    }

    public function testRejectsA2uiUnsafeUrlAndUnknownSurface(): void
    {
        $doc = $this->a2uiDoc();
        $doc['views'][0]['a2ui'][1]['updateComponents']['components'][] = ['id' => 'img', 'component' => 'Image', 'url' => 'javascript:alert(1)'];
        $doc['views'][0]['a2ui'][] = ['version' => 'v0.9', 'updateDataModel' => ['surfaceId' => 'ghost', 'path' => '/a', 'value' => 1]];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        $messages = implode(' | ', array_column($result['errors'], 'message'));
        self::assertStringContainsString('https uniquement', $messages);
        self::assertStringContainsString('Surface inconnue', $messages);
    }

    public function testRejectsA2uiOtherCatalogAndDottedPath(): void
    {
        $doc = $this->a2uiDoc();
        $doc['views'][0]['a2ui'][0]['createSurface']['catalogId'] = 'https://example.com/catalog.json';
        $doc['views'][0]['a2ui'][2]['updateDataModel']['path'] = '/show/a.b';
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        $messages = implode(' | ', array_column($result['errors'], 'message'));
        self::assertStringContainsString('catalogue de base', $messages);
        self::assertStringContainsString('"."', $messages);
    }

    public function testActionStoreMustBeDeclared(): void
    {
        $doc = $this->a2uiDoc();
        $doc['views'][0]['actionStore'] = 'nope';
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('actionStore', $result['errors'][0]['message']);

        $doc = $this->minimalDoc();
        $doc['views'][0]['actionStore'] = 'booking';
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('vues a2ui', $result['errors'][0]['message']);
    }

    public function testA2uiBindings(): void
    {
        $doc = $this->a2uiDoc();
        $doc['views'][0]['a2uiBindings'] = ['/booking' => 'booking'];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        $doc['views'][0]['a2uiBindings'] = ['/a.b' => 'booking', '/x' => 'nope'];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertCount(2, $result['errors']);

        $doc = $this->minimalDoc();
        $doc['views'][0]['a2uiBindings'] = ['/x' => 'booking'];
        self::assertFalse($this->validator->validate($doc)['valid']);
    }

    public function testAcceptsA2uiFormComponents(): void
    {
        $doc = $this->a2uiDoc();
        $extra = [
            ['id' => 'cb', 'component' => 'CheckBox', 'label' => 'OK', 'value' => ['path' => '/form/ok']],
            ['id' => 'cp', 'component' => 'ChoicePicker', 'variant' => 'multipleSelection', 'value' => ['path' => '/form/o'], 'options' => [['label' => 'A', 'value' => 'a']]],
            ['id' => 'sl', 'component' => 'Slider', 'min' => 0, 'max' => 10, 'value' => ['path' => '/form/n']],
            ['id' => 'dt', 'component' => 'DateTimeInput', 'enableDate' => true, 'value' => ['path' => '/form/d']],
            ['id' => 'tb', 'component' => 'Tabs', 'tabs' => [['title' => 'Un', 'child' => 'cb'], ['title' => 'Deux', 'child' => 'cp']]],
            ['id' => 'md', 'component' => 'Modal', 'trigger' => 'book', 'content' => 'sl'],
        ];
        array_push($doc['views'][0]['a2ui'][1]['updateComponents']['components'], ...$extra);
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        $doc['views'][0]['a2ui'][1]['updateComponents']['components'][] = ['id' => 'bad', 'component' => 'Tabs', 'tabs' => [['title' => ['path' => '/t'], 'child' => 'cb']]];
        $doc['views'][0]['a2ui'][1]['updateComponents']['components'][] = ['id' => 'bad2', 'component' => 'ChoicePicker', 'value' => ['path' => '/x'], 'options' => [['label' => 'A']]];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertCount(2, $result['errors']);
    }

    public function testA2uiMessagesMustBeWellFormed(): void
    {
        $doc = $this->a2uiDoc();
        $doc['views'][0]['a2ui'][] = ['version' => 'v0.8', 'deleteSurface' => ['surfaceId' => 'booking'], 'createSurface' => []];
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        $messages = implode(' | ', array_column($result['errors'], 'message'));
        self::assertStringContainsString('v0.9', $messages);
        self::assertStringContainsString('exactement un', $messages);
    }

    private function a2uiDoc(): array
    {
        $doc = $this->minimalDoc();
        $doc['data'] = ['stores' => ['booking' => ['reducer' => '$state', 'initial' => ['count' => 0]]]];
        $doc['views'][0] = [
            'id' => 'home',
            'title' => 'Réserver',
            'actionStore' => 'booking',
            'a2ui' => [
                ['version' => 'v0.9', 'createSurface' => ['surfaceId' => 'booking', 'catalogId' => 'https://a2ui.org/specification/v0_9/catalogs/basic/catalog.json']],
                ['version' => 'v0.9', 'updateComponents' => ['surfaceId' => 'booking', 'components' => [
                    ['id' => 'title', 'component' => 'Text', 'variant' => 'h3', 'text' => ['path' => '/show/title']],
                    ['id' => 'qty', 'component' => 'TextField', 'label' => 'Places', 'value' => ['path' => '/form/qty']],
                    ['id' => 'root', 'component' => 'Column', 'children' => ['title', 'qty', 'book']],
                    ['id' => 'book-label', 'component' => 'Text', 'text' => 'Réserver'],
                    ['id' => 'book', 'component' => 'Button', 'variant' => 'primary', 'child' => 'book-label',
                        'action' => ['event' => ['name' => 'book', 'context' => ['qty' => ['path' => '/form/qty'], 'n' => 1]]]],
                ]]],
                ['version' => 'v0.9', 'updateDataModel' => ['surfaceId' => 'booking', 'path' => '/', 'value' => ['show' => ['title' => 'Concert'], 'form' => ['qty' => 2]]]],
            ],
        ];

        return $doc;
    }

    private function minimalDoc(): array
    {
        return [
            'schema' => 'artifacts/1',
            'title' => 'Demo',
            'defaultView' => 'home',
            'views' => [
                [
                    'id' => 'home',
                    'title' => 'Accueil',
                    'root' => [
                        'nodes' => [
                            ['tagName' => 'div', 'attributes' => ['class' => 'p-4']],
                        ],
                    ],
                ],
            ],
        ];
    }

    public function testAcceptsGoogleFonts(): void
    {
        $doc = ['schema' => 'artifacts/1', 'title' => 'F', 'defaultView' => 'home',
            'fonts' => ['Patrick Hand', 'Fredoka:wght@400;700', 'Lora:ital,wght@0,400;1,400'],
            'views' => [['id' => 'home', 'title' => 'H', 'root' => ['nodes' => [['tagName' => 'div']]]]]];
        self::assertTrue($this->validator->validate($doc)['valid']);
    }

    public function testAcceptsFontFiles(): void
    {
        $doc = ['schema' => 'artifacts/1', 'title' => 'F', 'defaultView' => 'home',
            'fontFiles' => [
                ['family' => 'Mon Titre', 'src' => '@asset:titre.woff2', 'weight' => '100 900', 'style' => 'normal'],
                ['family' => 'Corps', 'src' => '@asset:corps-it.woff2', 'weight' => '400', 'style' => 'italic'],
                ['family' => 'Simple', 'src' => '@asset:simple.woff2'],
            ],
            'views' => [['id' => 'home', 'title' => 'H', 'root' => ['nodes' => [['tagName' => 'div']]]]]];
        self::assertSame([], $this->validator->validate($doc)['errors']);
    }

    public function testRejectsBadFontFiles(): void
    {
        $doc = ['schema' => 'artifacts/1', 'title' => 'F', 'defaultView' => 'home',
            'fontFiles' => [
                ['family' => 'A', 'src' => 'https://evil.example/f.woff2'],
                ['family' => 'B;}body{x:y', 'src' => '@asset:b.woff2'],
                ['family' => 'C', 'src' => '@asset:c.ttf'],
                ['family' => 'D', 'src' => '@asset:d.woff2', 'weight' => 'bold', 'style' => 'oblique'],
                ['family' => 'E', 'src' => '@asset:e.woff2', 'url' => 'x'],
                ['family' => 'F', 'src' => '@asset:f.woff2'],
            ],
            'views' => [['id' => 'home', 'title' => 'H', 'root' => ['nodes' => [['tagName' => 'div']]]]]];
        $r = $this->validator->validate($doc);
        self::assertFalse($r['valid']);
        $paths = array_column($r['errors'], 'path');
        foreach (['/fontFiles/0/src', '/fontFiles/1/family', '/fontFiles/2/src', '/fontFiles/3/weight', '/fontFiles/3/style', '/fontFiles/4/url', '/fontFiles'] as $p) {
            self::assertContains($p, $paths, $p);
        }
        self::assertFalse($this->validator->validate(['schema' => 'artifacts/1', 'title' => 'F', 'defaultView' => 'home', 'fontFiles' => 'x', 'views' => $doc['views']])['valid']);
    }

    public function testViewTransition(): void
    {
        $views = [['id' => 'a', 'title' => 'A', 'root' => ['nodes' => [['tagName' => 'div']]]], ['id' => 'b', 'title' => 'B', 'root' => ['nodes' => [['tagName' => 'div']]]]];
        foreach (['fade', 'slide', 'zoom'] as $t) {
            self::assertSame([], $this->validator->validate(['schema' => 'artifacts/1', 'title' => 'T', 'defaultView' => 'a', 'viewTransition' => $t, 'views' => $views])['errors'], $t);
        }
        $r = $this->validator->validate(['schema' => 'artifacts/1', 'title' => 'T', 'defaultView' => 'a', 'viewTransition' => 'spin', 'views' => $views]);
        self::assertFalse($r['valid']);
        self::assertSame('/viewTransition', $r['errors'][0]['path']);
    }

    public function testRejectsBadFonts(): void
    {
        $doc = ['schema' => 'artifacts/1', 'title' => 'F', 'defaultView' => 'home',
            'fonts' => ['https://evil.example/x.css', 'Roboto&family=X', 'a', 'B', 'C'],
            'views' => [['id' => 'home', 'title' => 'H', 'root' => ['nodes' => [['tagName' => 'div']]]]]];
        $r = $this->validator->validate($doc);
        self::assertFalse($r['valid']);
        self::assertCount(4, $r['errors']); // trop de polices + URL + injection + minuscule
    }


    public function testSonicPatchErrorsAreReportedBeforePublication(): void
    {
        $dir = \dirname(__DIR__, 2).'/config/artifacts';
        $validator = new ArtifactDocumentValidator($dir.'/catalog.json', $dir.'/sdui.schema.json', new \App\Service\ArtifactScriptsCatalog($dir.'/scripts-catalog.json'));
        $patch = static fn (array $nodes): array => ['tagName' => 'sonic-patch', 'attributes' => ['id' => 'p'], 'nodes' => $nodes];
        $voice = ['tagName' => 'sonic-voice', 'nodes' => [
            ['tagName' => 'sonic-osc', 'attributes' => ['name' => 'o']],
            ['tagName' => 'sonic-lfo', 'attributes' => ['name' => 'l']],
            ['tagName' => 'sonic-mod', 'attributes' => ['name' => 'vib', 'from' => 'l', 'to' => 'o.detune', 'amount' => '0']],
        ]];
        $doc = static function (array $descriptor): array {
            return ['schema' => 'artifacts/1', 'title' => 'Synthé', 'defaultView' => 'v', 'views' => [['id' => 'v', 'title' => 'v', 'root' => $descriptor]]];
        };

        // Profondeur réglée via le câble nommé, paramètre posé par la bibliothèque : accepté.
        $ok = $validator->validate($doc([
            'library' => ['P' => ['tagName' => 'sonic-param', 'attributes' => ['ramp-s' => '0.03']]],
            'nodes' => [$patch([$voice, ['libraryKey' => 'P', 'attributes' => ['to' => 'vib.amount', 'source' => 'x.vib']]])],
        ]));
        self::assertTrue($ok['valid'], json_encode($ok['errors'], JSON_UNESCAPED_UNICODE));

        // « sonic-param to=lfo.amount » : le compilateur refuserait tout le patch (plus de son).
        $bad = $validator->validate($doc(['nodes' => [$patch([$voice, ['tagName' => 'sonic-param', 'attributes' => ['to' => 'l.amount', 'source' => 'x.vib']]])]]));
        self::assertFalse($bad['valid']);
        self::assertStringContainsString('sonic-patch : sonic-param to="l.amount"', $bad['errors'][0]['message']);
    }

    public function testLintFlagsUnknownSinkStoreAndUnhandledKey(): void
    {
        $doc = [
            'data' => ['sinks' => ['out' => ['collection' => 'c', 'from' => 'ghost.outbox', 'ack' => 'nope']]],
            'views' => [['id' => 'v', 'root' => ['tagName' => 'div', 'nodes' => [
                ['tagName' => 'sonic-store', 'attributes' => ['id' => 'game', 'reducer' => "\$action.type='jump'?1:0"]],
                ['tagName' => 'sonic-keyboard', 'attributes' => ['store' => 'game', 'keymap' => '{"Space":"jump","KeyP":"pause"}']],
            ]]]],
        ];
        $messages = array_column($this->validator->lint($doc), 'message');
        self::assertCount(3, $messages);
        self::assertStringContainsString('ghost', $messages[0]);
        self::assertStringContainsString('nope', $messages[1]);
        self::assertStringContainsString('pause', $messages[2]);
    }

    public function testLintFlagsThreeScript(): void
    {
        $doc = ['scripts' => ['chartjs', 'three'], 'views' => [['id' => 'v', 'root' => ['tagName' => 'sonic-3d']]]];
        $warnings = $this->validator->lint($doc);
        self::assertSame('/scripts/1', $warnings[0]['path'] ?? null);
        self::assertStringContainsString('deuxième copie de Three.js', $warnings[0]['message']);
        self::assertSame([], array_filter($this->validator->lint(['scripts' => ['chartjs']] + $doc), static fn (array $w): bool => str_starts_with($w['path'], '/scripts')));
    }

    public function testAcceptsPlainTextContentAndNodeId(): void
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root']['nodes'] = [
            ['tagName' => 'span', 'nodeId' => 'titre', 'attributes' => ['id' => 'titre'], 'textContent' => 'Bienvenue'],
            ['tagName' => 'p', 'textContent' => '<b>pas du HTML</b> : rendu comme texte brut'],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));
    }

    public function testRejectsBadTextContentAndNodeId(): void
    {
        $doc = $this->minimalDoc();
        $cases = [
            ['textContent', ['not', 'a string'], 'chaîne'],
            ['textContent', str_repeat('a', ArtifactDocumentValidator::MAX_TEXT_CONTENT + 1), 'trop long'],
            ['nodeId', '1titre', 'nodeId'],
            ['nodeId', 'a b', 'nodeId'],
            ['nodeId', str_repeat('a', 65), 'nodeId'],
            ['nodeId', ['x'], 'nodeId'],
        ];
        foreach ($cases as [$key, $value, $needle]) {
            $doc['views'][0]['root']['nodes'] = [['tagName' => 'p', $key => $value]];
            $result = $this->validator->validate($doc);
            self::assertFalse($result['valid'], $key.' '.json_encode($value));
            self::assertStringContainsString($needle, $result['errors'][0]['message']);
        }
        // Les clés dangereuses restent refusées, textContent ne les rend pas acceptables.
        $doc['views'][0]['root']['nodes'] = [['tagName' => 'p', 'textContent' => 'x', 'innerHTML' => '<b>x</b>']];
        self::assertFalse($this->validator->validate($doc)['valid']);
    }

    public function testTimelineDescriptor(): void
    {
        $timeline = static fn (string $descriptor): array => ['tagName' => 'sonic-timeline', 'attributes' => ['time-source' => 'clock.t', 'descriptor' => $descriptor]];
        $doc = $this->minimalDoc();

        // prefix / suffix sont des champs légitimes des nœuds `text` d'une timeline.
        $ok = json_encode(['duration' => 3, 'root' => ['type' => 'seq', 'nodes' => [
            ['type' => 'tween', 'targets' => ['titre'], 'props' => ['opacity' => [0, 1]], 'duration' => 0.8],
            ['type' => 'text', 'mode' => 'count', 'targets' => ['n'], 'from' => 0, 'to' => 100, 'prefix' => '≈ ', 'suffix' => ' %'],
        ]]], JSON_UNESCAPED_UNICODE);
        $doc['views'][0]['root']['nodes'] = [['tagName' => 'sonic-clock', 'attributes' => ['dataProvider' => 'clock', 'duration' => '4', 'mode' => 'loop']], $timeline($ok)];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        $bad = [
            'JSON cassé' => '{"root": ',
            'pas un objet' => '"juste du texte"',
            'clé js' => '{"root":{"type":"tween","targets":["a"],"props":{},"js":"alert(1)"}}',
            'css imbriqué' => '{"root":{"type":"seq","nodes":[{"type":"tween","targets":["a"],"props":{},"css":"x"}]}}',
            'trop gros' => '{"root":{"type":"set","path":"a.b","value":"'.str_repeat('x', ArtifactDocumentValidator::MAX_TIMELINE_DESCRIPTOR).'"}}',
        ];
        foreach ($bad as $label => $descriptor) {
            $doc['views'][0]['root']['nodes'] = [$timeline($descriptor)];
            self::assertFalse($this->validator->validate($doc)['valid'], $label);
        }
    }

    public function testSingletonLimitsForRoomsAndDeviceApi(): void
    {
        $doc = $this->minimalDoc();
        foreach (['sonic-p2p', 'sonic-pointer-lock', 'sonic-wake-lock', 'sonic-orientation'] as $tag) {
            $doc['views'][0]['root']['nodes'] = [['tagName' => $tag, 'attributes' => ['id' => 'a']]];
            $result = $this->validator->validate($doc);
            self::assertTrue($result['valid'], $tag.' '.json_encode($result['errors']));

            $doc['views'][0]['root']['nodes'] = [['tagName' => $tag], ['tagName' => $tag]];
            $result = $this->validator->validate($doc);
            self::assertFalse($result['valid'], $tag);
            self::assertStringContainsString('Trop de '.$tag, $result['errors'][0]['message']);
        }
        // Plusieurs horloges, animations ou plein écran : pas de limite de ressource.
        $doc['views'][0]['root']['nodes'] = [
            ['tagName' => 'sonic-clock', 'attributes' => ['dataProvider' => 'c1']],
            ['tagName' => 'sonic-clock', 'attributes' => ['dataProvider' => 'c2']],
            ['tagName' => 'sonic-animate', 'attributes' => ['recipe' => 'reveal']],
            ['tagName' => 'sonic-fullscreen', 'attributes' => ['id' => 'fs']],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        // Bouton « Plein écran » : sonic-button dans sonic-fullscreen, zone data-fullscreen-root, repli simulé.
        $doc['views'][0]['root']['nodes'] = [
            ['tagName' => 'div', 'attributes' => ['id' => 'atelier', 'data-fullscreen-root' => ''], 'nodes' => [
                ['tagName' => 'sonic-fullscreen', 'attributes' => ['id' => 'fs', 'fallback' => 'simulate'], 'nodes' => [
                    ['tagName' => 'sonic-button', 'attributes' => ['variant' => 'ghost'], 'nodes' => [
                        ['tagName' => 'span', 'attributes' => ['swap' => 'off', 'text' => 'Plein écran']],
                        ['tagName' => 'span', 'attributes' => ['swap' => 'on', 'text' => 'Quitter']],
                    ]],
                ]],
                ['tagName' => 'sonic-fullscreen', 'attributes' => ['target' => 'atelier', 'fallback' => 'none', 'for' => 'b2']],
            ]],
        ];
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));
        $payload = $this->validator->mcpCatalogPayload(true, ['__none__'], ['appareil'], false);
        self::assertStringContainsString('data-fullscreen-root', $payload['rules']['appareil']);
        self::assertStringContainsString('fallback', $payload['rules']['appareil']);
    }

    public function testCatalogPayloadExplainsProcgenPartsAndStates(): void
    {
        $payload = $this->validator->mcpCatalogPayload(true, ['__none__'], ['procgen'], false);
        self::assertStringContainsString('PARTIES MOBILES', $payload['rules']['procgen']);
        self::assertStringContainsString('pick.part', $payload['rules']['procgen']);
        self::assertStringContainsString('stateFx', $payload['rules']['procgen']);
        self::assertStringContainsString('door.fl', $payload['rules']['procgen']);
    }

    public function testCatalogPayloadExplainsProcgenDriving(): void
    {
        $payload = $this->validator->mcpCatalogPayload(true, ['__none__'], ['procgen'], false);
        self::assertStringContainsString('CONDUITE', $payload['rules']['procgen']);
        self::assertStringContainsString('action:"board"', $payload['rules']['procgen']);
        self::assertStringContainsString('throttle', $payload['rules']['procgen']);
        self::assertStringContainsString('state-out.vehicles', $payload['rules']['procgen']);
    }

    public function testCatalogPayloadExplainsProcgenLayerMoves(): void
    {
        $payload = $this->validator->mcpCatalogPayload(true, ['__none__'], ['procgen'], false);
        self::assertStringContainsString('layers[i].moves[index]', $payload['rules']['procgen']);
        self::assertStringContainsString('remove [index]', $payload['rules']['procgen']);
    }

    public function testCatalogPayloadExplainsProcgenEmitters(): void
    {
        $payload = $this->validator->mcpCatalogPayload(true, ['__none__'], ['procgen'], false);
        self::assertStringContainsString('recipe.emitters', $payload['rules']['procgen']);
        self::assertStringContainsString('altitude', $payload['rules']['procgen']);
        self::assertStringContainsString('impact {hits', $payload['rules']['procgen']);
    }

    public function testCatalogPayloadExplainsProcgenPostProcessing(): void
    {
        $payload = $this->validator->mcpCatalogPayload(true, ['__none__'], ['procgen'], false);
        self::assertStringContainsString('style.post', $payload['rules']['procgen']);
        self::assertStringContainsString('kuwahara-aniso', $payload['rules']['procgen']);
        self::assertStringContainsString('snap: false', $payload['rules']['procgen']);
        self::assertStringContainsString('recipe.physics', $payload['rules']['procgen']);
        self::assertStringContainsString('settle', $payload['rules']['procgen']);
        self::assertStringContainsString('textile.laundry', $payload['rules']['procgen']);
        self::assertStringContainsString('style.matieres', $payload['rules']['procgen']);
        self::assertStringContainsString('recipe.weather', $payload['rules']['procgen']);
        self::assertStringContainsString('chimney.N', $payload['rules']['procgen']);
    }

    public function testCatalogPayloadExplainsMondes(): void
    {
        $payload = $this->validator->mcpCatalogPayload(true, ['__none__'], ['monde'], false);
        self::assertContains('monde', ArtifactDocumentValidator::LONG_RULES);
        self::assertStringContainsString('bipede', $payload['rules']['monde']);
        self::assertStringContainsString('clipSpeed', $payload['rules']['monde']);
        self::assertStringContainsString('view2d', $payload['rules']['monde']);
        self::assertStringContainsString('PREFABS PARAMÉTRÉS', $payload['rules']['monde']);
        self::assertStringContainsString('mondeInfo.conflicts', $payload['rules']['monde']);
        self::assertStringContainsString('ESPACE', $payload['rules']['monde']);
        self::assertStringContainsString('COLLISIONS', $payload['rules']['monde']);
        $mobilier = $this->validator->mcpCatalogPayload(true, ['__none__'], ['mobilier'], false);
        self::assertContains('mobilier', ArtifactDocumentValidator::LONG_RULES);
        self::assertStringContainsString('mezzanine', $mobilier['rules']['mobilier']);
        $payload = $this->validator->mcpCatalogPayload(true, ['__none__'], ['monde2d'], false);
        self::assertContains('monde2d', ArtifactDocumentValidator::LONG_RULES);
        self::assertStringContainsString('personnage', $payload['rules']['monde2d']);
        self::assertStringContainsString('flip', $payload['rules']['monde2d']);
    }

    public function testCatalogPayloadExplainsAnimationDeviceAndRooms(): void
    {
        $payload = $this->validator->mcpCatalogPayload(true, ['__none__']);
        foreach (['animation', 'appareil', 'salons'] as $topic) {
            self::assertArrayHasKey($topic, $payload['rules'], $topic);
            self::assertContains($topic, ArtifactDocumentValidator::LONG_RULES);
        }
        self::assertStringContainsString('sonic-animate', $payload['rules']['animation']);
        self::assertStringContainsString('time-source', $payload['rules']['animation']);
        self::assertStringContainsString('JSON EN CHAÎNE', $payload['rules']['animation']);
        self::assertStringContainsString('GESTE OBLIGATOIRE', $payload['rules']['appareil']);
        self::assertStringContainsString('sonic-capabilities', $payload['rules']['appareil']);
        self::assertStringContainsString('sonic-p2p', $payload['rules']['salons']);
        self::assertStringContainsString('N’écris NI artifact, NI api', $payload['rules']['salons']);
        self::assertStringContainsString('textContent', $payload['rules']['donnees']);

        // Demandés un par un, les thèmes sont les seuls règles longues renvoyées.
        $only = $this->validator->mcpCatalogPayload(true, ['__none__'], ['salons'], false);
        self::assertArrayHasKey('salons', $only['rules']);
        self::assertFalse(isset($only['rules']['animation']) || isset($only['rules']['appareil']) || isset($only['rules']['audio']));
    }

    public function testMediaRuleExplainsCameraTrackSettings(): void
    {
        $media = $this->validator->mcpCatalogPayload(true, ['__none__'])['rules']['media'];
        foreach (['camCapabilities', 'adjust=', 'camSettings', 'applied, jamais desired', 'ptz'] as $needle) {
            self::assertStringContainsString($needle, $media);
        }
    }

    public function testScenes2dSpritesLayersAndNodesPlane(): void
    {
        $doc = $this->minimalDoc();
        $ok = [
            ['tagName' => 'sonic-physics', 'attributes' => ['id' => 'monde', 'nodes-plane' => 'screen']],
            ['tagName' => 'sonic-stage', 'attributes' => ['dataProvider' => 'mondeState', 'width' => '800', 'height' => '450'], 'nodes' => [['tagName' => 'div', 'attributes' => ['id' => 'b1']]]],
            ['tagName' => 'sonic-2d', 'attributes' => ['dataProvider' => 'mondeState', 'layers' => 'ciel:0 decor:0.35 monde:1:y hud:0'], 'nodes' => [
                ['tagName' => 'sonic-sprite', 'attributes' => ['name' => 'b1', 'r' => '20']],
                ['tagName' => 'sonic-sprite', 'attributes' => ['name' => 'img', 'shape' => 'image', 'src' => 'data:image/png;base64,iVBORw0KGgo=']],
                ['tagName' => 'sonic-sprite', 'attributes' => ['name' => 'web', 'shape' => 'image', 'src' => 'https://exemple.org/a.png']],
            ]],
        ];
        $doc['views'][0]['root']['nodes'] = $ok;
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        $bad = [
            [['tagName' => 'sonic-sprite', 'attributes' => ['src' => 'http://exemple.org/a.png']], 'sonic-sprite'],
            [['tagName' => 'sonic-sprite', 'attributes' => ['src' => 'data:image/png;base64,'.str_repeat('A', 70 * 1024)]], 'trop volumineux'],
            [['tagName' => 'sonic-2d', 'attributes' => ['layers' => 'ciel:0 monde:un']], 'layers'],
            [['tagName' => 'sonic-physics', 'attributes' => ['nodes-plane' => 'xyz']], 'nodes-plane'],
        ];
        foreach ($bad as [$node, $needle]) {
            $doc['views'][0]['root']['nodes'] = [$node];
            $result = $this->validator->validate($doc);
            self::assertFalse($result['valid'], $needle);
            self::assertStringContainsString($needle, json_encode($result['errors'], JSON_UNESCAPED_UNICODE));
        }

        $doc['views'][0]['root']['nodes'] = array_fill(0, 5, ['tagName' => 'sonic-2d']);
        $result = $this->validator->validate($doc);
        self::assertFalse($result['valid']);
        self::assertStringContainsString('Trop de sonic-2d', $result['errors'][0]['message']);
    }

    public function testCatalogPayloadExplains2dScenesAndNodesFormat(): void
    {
        self::assertContains('2d', ArtifactDocumentValidator::LONG_RULES);
        $rules = $this->validator->mcpCatalogPayload(true, ['__none__'], ['2d', 'physique', 'animation', '3d'], false)['rules'];
        foreach (['sonic-stage', 'sonic-2d', 'sonic-sprite', 'RADIANS', 'layers', 'pick-empty', 'camera="jeu.camera"'] as $needle) {
            self::assertStringContainsString($needle, $rules['2d']);
        }
        self::assertStringContainsString('nodes-plane="screen"', $rules['physique']);
        self::assertStringContainsString('rest {bodies', $rules['physique']);
        self::assertStringContainsString('nodes-out', $rules['animation']);
        self::assertStringContainsString('nodes-plane="xz"', $rules['3d']);
    }

    /** @param list<array<string, mixed>> $nodes */
    private function docWithNodes(array $nodes): array
    {
        $doc = $this->minimalDoc();
        $doc['views'][0]['root'] = ['nodes' => $nodes];

        return $doc;
    }

    public function testAcceptsListTemplateWithSafeBindings(): void
    {
        $doc = $this->docWithNodes([[
            'tagName' => 'sonic-list',
            'attributes' => ['dataProvider' => 'vue'],
            'nodes' => [[
                'tagName' => 'template',
                'nodes' => [[
                    'tagName' => 'sonic-action',
                    'attributes' => ['target' => 'etat', 'type' => 'select', 'data-bind' => '', '::payload' => '$id'],
                    'nodes' => [
                        ['tagName' => 'sonic-value', 'attributes' => ['key' => 'nom']],
                        ['tagName' => 'span', 'attributes' => ['data-bind' => '', '::text-content' => '$ville ($dep)', '::class' => 'ligne $etat']],
                        ['tagName' => 'a', 'attributes' => ['data-bind' => '', '::href' => 'https://www.google.com/maps/search/?api=1&query=$adresse', 'target' => '_blank'], 'textContent' => 'Carte'],
                    ],
                ]],
            ]],
        ]]);
        $result = $this->validator->validate($doc);
        self::assertTrue($result['valid'], json_encode($result['errors']));
    }

    public function testRejectsHtmlEventAndStyleBindings(): void
    {
        foreach (['::inner-html', '::outer-html', '::onclick', '::style', '::srcdoc'] as $attr) {
            $doc = $this->docWithNodes([[
                'tagName' => 'sonic-subscriber',
                'attributes' => ['dataProvider' => 'etat'],
                'nodes' => [['tagName' => 'div', 'attributes' => ['data-bind' => '', $attr => '$q']]],
            ]]);
            $result = $this->validator->validate($doc);
            self::assertFalse($result['valid'], $attr);
            self::assertStringContainsString('interdite', json_encode($result['errors'], JSON_UNESCAPED_UNICODE), $attr);
        }
    }

    public function testOnceIsNotAnEventHandler(): void
    {
        $ok = $this->docWithNodes([['tagName' => 'sonic-animate', 'attributes' => ['recipe' => 'reveal', 'once' => 'false'], 'nodes' => [['tagName' => 'p', 'textContent' => 'x']]]]);
        $result = $this->validator->validate($ok);
        self::assertTrue($result['valid'], json_encode($result['errors']));

        $bad = $this->docWithNodes([['tagName' => 'div', 'attributes' => ['onclick' => 'x()']]]);
        self::assertFalse($this->validator->validate($bad)['valid']);
    }

    public function testRejectsBindingFormatsThatEvaluateCode(): void
    {
        foreach (['|$q', ' |alert(1)', 'js|$q', 'x js|1'] as $value) {
            $doc = $this->docWithNodes([['tagName' => 'span', 'attributes' => ['data-bind' => '', '::text-content' => $value]]]);
            $result = $this->validator->validate($doc);
            self::assertFalse($result['valid'], $value);
            self::assertStringContainsString('code', json_encode($result['errors'], JSON_UNESCAPED_UNICODE), $value);
        }
    }

    public function testRejectsUrlBindingStartingWithData(): void
    {
        foreach (['$url', 'http://x.test/$a', '  $u', 'javascript:$u'] as $value) {
            $doc = $this->docWithNodes([['tagName' => 'a', 'attributes' => ['data-bind' => '', '::href' => $value]]]);
            $result = $this->validator->validate($doc);
            self::assertFalse($result['valid'], $value);
        }
    }

    public function testListRuleSteersToSdui(): void
    {
        $rules = json_encode($this->validator->mcpCatalogPayload(true, null, null, false)["rules"] ?? [], JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('sonic-list', $rules);
        self::assertStringNotContainsStringCompat('se fait en vue A2UI', $rules);
    }

    private static function assertStringNotContainsStringCompat(string $needle, string $haystack): void
    {
        self::assertFalse(str_contains($haystack, $needle), $needle);
    }
}
