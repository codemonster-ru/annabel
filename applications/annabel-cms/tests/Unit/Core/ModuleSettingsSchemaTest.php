<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Core;

use Codemonster\Cms\Modules\Core\ModuleManifest;
use Codemonster\Cms\Modules\Core\ModuleSettingsSchema;
use Codemonster\Cms\Support\StrictJson;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ModuleSettingsSchemaTest extends TestCase
{
    public function testSettingsUseTypedTransportAndLocalizedOptions(): void
    {
        $module = ModuleManifest::read(dirname(__DIR__, 2) . '/fixtures/modules-v2/noticeboard');
        $schema = $module->metadata['settings_schema'];
        self::assertInstanceOf(ModuleSettingsSchema::class, $schema);
        $valid = $schema->envelope(StrictJson::decode(
            '{"expected_revision":1,"values":{"enabled":true,"heading":"Hours","message":"First\nsecond","tone":"important","contact_extension":17}}',
            8,
        ), true);
        self::assertSame([], $schema->invalidFields($valid['values']));
        self::assertSame(['enabled', 'heading', 'message', 'tone', 'contact_extension'], $schema->invalidFields([
            'enabled' => 1,
            'heading' => "no\nline",
            'message' => str_repeat('я', 161),
            'tone' => 'unknown',
            'contact_extension' => '17',
        ]));
        $localized = array_column($schema->fields($module, 'ru-RU'), null, 'key');
        self::assertSame('Заголовок', $localized['heading']['label']);
        self::assertSame('Важно', $localized['tone']['options'][1]['label']);
        $this->expectException(RuntimeException::class);
        $schema->envelope(StrictJson::decode('{"expected_revision":"1","values":{}}', 8), true);
    }
}
