<?php

namespace Tests\Unit;

use App\Platform\Localization\CatalogRegistry;
use Tests\TestCase;

final class ExtensionsLocalizationTest extends TestCase
{
    public function test_native_labels_load_through_the_actual_integrity_checked_registry(): void
    {
        foreach (['en' => 'Extensions', 'pt_BR' => 'Extensões', 'es' => 'Extensiones'] as $locale => $label) {
            $base = app(CatalogRegistry::class)->base($locale);
            $this->assertSame($label, $base['messages']['community']['extensions.title']);
            $this->assertNotEmpty($base['messages']['community']['extensions.import_scope']);
        }
    }
}
