<?php
namespace App\Services\SupplierImporter;

use Illuminate\Support\Arr;

class SpecExtractor
{
    public function extract(array $details): array
    {
        $spec = [];
        $general = Arr::get($details, 'data.GeneralInfo', []);
        $spec['gtin']  = Arr::first(Arr::get($general, 'GTIN', []));
        $spec['brand'] = Arr::get($general, 'Brand') ?: '';
        $spec['model'] = Arr::get($general, 'Title') ?: '';
        $spec['name']  = Arr::get($general, 'ProductName') ?: '';

        $cat = Arr::get($general, 'Category.Name.Value', '');
        $spec['category'] = match (strtolower($cat)) {
            'computer cases' => 'case',
            'motherboards'   => 'motherboard',
            'memory'         => 'ram',
            'power supplies' => 'psu',
            default          => 'unknown',
        };

        $features = Arr::get($details, 'data.FeaturesGroups', []);
        foreach ($features as $group) {
            $fg = Arr::get($group, 'Name.Value', '');
            foreach (Arr::get($group, 'Features.Items', []) as $item) {
                $key   = strtolower(str_replace(' ', '_', $fg . '_' . Arr::get($item, 'Name.Value', '')));
                $value = Arr::get($item, 'Value.Value', '');
                $spec[$key] = $value;
            }
        }

        return $spec;
    }
}
