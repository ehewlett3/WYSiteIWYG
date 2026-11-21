<?php
declare(strict_types=1);

namespace WYSiteIWYG\Plugins;

use RuntimeException;
use WYSiteIWYG\Filesystem;

/**
 * PLG-1: values for a plugin's settings schema, stored in
 * edit/storage/plugins/<id>/settings.local.php. Unknown keys are dropped and
 * every value is coerced to its field type on save.
 */
final class PluginSettings
{
    private string $path;
    /** @var array<int, array<string, mixed>> */
    private array $schema;
    /** @var array<string, mixed>|null */
    private ?array $values = null;

    /** @param array<int, array<string, mixed>> $schema */
    public function __construct(string $path, array $schema)
    {
        $this->path = $path;
        $this->schema = $schema;
    }

    /** @return array<int, array<string, mixed>> */
    public function schema(): array
    {
        return $this->schema;
    }

    public function get(string $key, mixed $fallback = null): mixed
    {
        $all = $this->all();

        return array_key_exists($key, $all) ? $all[$key] : $fallback;
    }

    /** @return array<string, mixed> every field, stored value or default */
    public function all(): array
    {
        if ($this->values === null) {
            $stored = is_file($this->path) ? require $this->path : [];
            $this->values = is_array($stored) ? $stored : [];
        }
        $out = [];
        foreach ($this->schema as $field) {
            $out[$field['key']] = array_key_exists($field['key'], $this->values) ? $this->values[$field['key']] : $field['default'];
        }

        return $out;
    }

    /**
     * Validate and store. Fields missing from $input keep their value, except
     * checkboxes (an unticked box is absent from a form post) when $fromForm.
     *
     * @param array<string, mixed> $input
     */
    public function save(array $input, bool $fromForm = false): void
    {
        $values = $this->all();
        foreach ($this->schema as $field) {
            $key = $field['key'];
            if (!array_key_exists($key, $input)) {
                if ($fromForm && $field['type'] === 'checkbox') {
                    $values[$key] = false;
                }
                continue;
            }
            $values[$key] = self::coerce($field, $input[$key]);
        }
        Filesystem::ensureDirectory(dirname($this->path));
        Filesystem::atomicWrite($this->path, "<?php\nreturn " . var_export($values, true) . ";\n");
        $this->values = $values;
    }

    /** @param array<string, mixed> $field */
    private static function coerce(array $field, mixed $value): mixed
    {
        $label = $field['label'];
        switch ($field['type']) {
            case 'checkbox':
                return !in_array($value, [false, 0, '0', '', null], true);
            case 'number':
                $value = trim((string) $value);
                if ($value === '') {
                    return $field['default'];
                }
                if (!is_numeric($value)) {
                    throw new RuntimeException($label . ' must be a number.');
                }
                return str_contains($value, '.') ? (float) $value : (int) $value;
            case 'select':
                $value = (string) $value;
                if (!array_key_exists($value, $field['options'])) {
                    throw new RuntimeException('Choose one of the listed options for ' . $label . '.');
                }
                return $value;
            case 'url':
                $value = trim((string) $value);
                if ($value !== '' && (filter_var($value, FILTER_VALIDATE_URL) === false || preg_match('#^https?://#i', $value) !== 1)) {
                    throw new RuntimeException($label . ' must be an http(s) URL.');
                }
                return $value;
            case 'textarea':
                return substr(str_replace("\r\n", "\n", (string) $value), 0, 20000);
            default:
                return substr(trim(str_replace(["\r", "\n"], ' ', (string) $value)), 0, 2000);
        }
    }
}
