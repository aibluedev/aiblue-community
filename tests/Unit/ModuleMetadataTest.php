<?php

namespace Tests\Unit;

use App\Platform\Modules\ModuleMetadata;
use PHPUnit\Framework\TestCase;

final class ModuleMetadataTest extends TestCase
{
    public function test_category_does_not_change_existing_dependencies(): void
    {
        foreach (['connector', 'administration', 'skill'] as $category) {
            $this->assertSame($category, ModuleMetadata::category(['category' => $category, 'kind' => 'skill']));
            $this->assertFalse(ModuleMetadata::requiresCore(['category' => $category, 'kind' => 'skill', 'requires_core' => false]));
        }
        $this->assertTrue(ModuleMetadata::requiresCore(['kind' => 'vertical', 'category' => 'connector', 'requires_core' => false]));
        $this->assertTrue(ModuleMetadata::requiresCore(['kind' => 'skill', 'requires_core' => true]));
        $this->assertFalse(ModuleMetadata::requiresCore([]));
    }
}
