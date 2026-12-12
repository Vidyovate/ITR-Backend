<?php

namespace App\Services;

use JsonSchema\Validator;

/**
 * Validates the generated ITR JSON against the department's official schema
 * (download from incometax.gov.in → Downloads → Schema, save as
 * storage/app/itr-schemas/ITR-1_2026.json — form + assessment year).
 */
class ItrSchemaValidator
{
    public function schemaPath(string $itr, int $assessmentYear): ?string
    {
        $dir = config('taxsaathi.itr.schema_dir');
        foreach (["{$itr}_{$assessmentYear}.json", str_replace('-', '', $itr) . "_{$assessmentYear}.json", "$itr.json"] as $name) {
            if (is_file("$dir/$name")) {
                return "$dir/$name";
            }
        }

        return null;
    }

    public function validate(array $json, string $itr, int $assessmentYear): array
    {
        $path = $this->schemaPath($itr, $assessmentYear);
        if (!$path) {
            return [
                'schema_found' => false,
                'valid' => null,
                'errors' => [],
                'message' => ['en' => "Official schema for $itr AY $assessmentYear not found in storage/app/itr-schemas — JSON was not schema-validated.", 'hi' => "$itr AY $assessmentYear का आधिकारिक स्कीमा storage/app/itr-schemas में नहीं मिला — JSON स्कीमा से जाँचा नहीं गया।"],
            ];
        }
        $data = json_decode(json_encode($json));
        $validator = new Validator();
        $validator->validate($data, (object) ['$ref' => 'file://' . realpath($path)]);
        $errors = array_map(fn ($e) => ['property' => $e['property'], 'message' => $e['message']], $validator->getErrors());

        return ['schema_found' => true, 'valid' => $validator->isValid(), 'errors' => array_slice($errors, 0, 100)];
    }
}
