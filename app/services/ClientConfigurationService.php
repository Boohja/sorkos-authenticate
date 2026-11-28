<?php

declare(strict_types=1);

namespace App\Services;

class ClientConfigurationService
{
    private const DEFINITIONS = [
        'branding' => [
            'column' => 'branding_json',
            'title' => 'Branding',
            'keys' => [
                'icon' => ['label' => 'Icon URL', 'type' => 'image_url', 'placeholder' => 'https://example.com/icon.svg'],
                'logo' => ['label' => 'Logo URL', 'type' => 'image_url', 'placeholder' => 'https://example.com/logo.svg'],
            ],
        ],
        'settings' => [
            'column' => 'settings_json',
            'title' => 'Settings',
            'keys' => [
                'account_deletion_url' => ['label' => 'Account deletion URL', 'type' => 'absolute_url', 'placeholder' => 'https://example.com/account/delete'],
                'session_revocation_url' => ['label' => 'Session revocation URL', 'type' => 'absolute_url', 'placeholder' => 'https://example.com/auth/sessions/revoke'],
                'user_deletion_url' => ['label' => 'User deletion URL', 'type' => 'absolute_url', 'placeholder' => 'https://example.com/auth/users/delete'],
            ],
        ],
    ];

    public function groups(array $client): array
    {
        $groups = [];

        foreach (self::DEFINITIONS as $groupKey => $definition) {
            $values = $this->decode((string) ($client[$definition['column']] ?? ''));
            if ($groupKey === 'settings') {
                unset($values['response_types']);
            }

            $entries = [];

            foreach ($values as $key => $value) {
                $entries[] = [
                    'key' => (string) $key,
                    'label' => (string) ($definition['keys'][$key]['label'] ?? $key),
                    'value' => $this->displayValue($value),
                ];
            }

            $available = [];

            foreach ($definition['keys'] as $key => $keyDefinition) {
                if (!array_key_exists($key, $values)) {
                    $available[] = [
                        'key' => $key,
                        'label' => $keyDefinition['label'],
                        'input_type' => in_array($keyDefinition['type'], ['image_url', 'absolute_url'], true) ? 'url' : 'text',
                        'placeholder' => $keyDefinition['placeholder'],
                    ];
                }
            }

            $groups[] = [
                'key' => $groupKey,
                'title' => $definition['title'],
                'entries' => $entries,
                'available' => $available,
            ];
        }

        return $groups;
    }

    public function formGroups(array $client, ?array $post): array
    {
        $groups = [];
        foreach (self::DEFINITIONS as $group => $definition) {
            $values = get_object_vars($this->configurationObject($client, $definition['column']));
            $fields = [];
            foreach ($definition['keys'] as $key => $field) {
                $fields[] = [
                    'key' => $key,
                    'label' => $field['label'],
                    'placeholder' => $field['placeholder'],
                    'value' => $post === null
                        ? $this->displayValue($values[$key] ?? '')
                        : AdminClientService::input((array) ($post['config'][$group] ?? []), $key),
                ];
            }

            $additional = [];
            foreach (array_diff_key($values, $definition['keys']) as $key => $value) {
                if ($group === 'settings' && $key === 'response_types') {
                    continue;
                }
                $additional[] = [
                    'key' => (string) $key,
                    'value' => $this->displayValue($value),
                    'remove' => in_array((string) $key, (array) ($post['remove_config'][$group] ?? []), true),
                ];
            }

            $groups[] = [
                'key' => $group,
                'title' => $definition['title'],
                'fields' => $fields,
                'additional' => $additional,
            ];
        }

        return $groups;
    }

    public function applyForm(array $source, array $post): array
    {
        $result = [];
        foreach (self::DEFINITIONS as $group => $definition) {
            $column = $definition['column'];
            $values = $this->configurationObject($source, $column);
            $original = clone $values;
            $submitted = (array) ($post['config'][$group] ?? []);

            foreach ($definition['keys'] as $key => $field) {
                if (!array_key_exists($key, $submitted)) {
                    continue;
                }
                $value = AdminClientService::input($submitted, $key);
                if ($value === $this->displayValue($values->$key ?? '')) {
                    continue;
                }
                if (trim($value) === '') {
                    unset($values->$key);
                    continue;
                }
                $normalized = $this->normalizeValue($value, $field['type']);
                if ($normalized === null || !mb_check_encoding($value, 'UTF-8')) {
                    throw new \DomainException('Enter a valid value for ' . $field['label'] . '.');
                }
                $values->$key = $normalized;
            }

            foreach ((array) ($post['remove_config'][$group] ?? []) as $key) {
                if (is_string($key) && !isset($definition['keys'][$key]) && !($group === 'settings' && $key === 'response_types')) {
                    unset($values->$key);
                }
            }

            $result[$column] = (array) $original === (array) $values
                ? ($source[$column] ?? null)
                : json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        return $result;
    }

    private function configurationObject(array $client, string $column): \stdClass
    {
        $value = json_decode((string) ($client[$column] ?? ''));
        return $value instanceof \stdClass ? $value : (object) (is_array($value) ? $value : []);
    }



    public function add(string $currentJson, string $group, string $key, string $value): ?string
    {
        $definition = self::DEFINITIONS[$group]['keys'][$key] ?? null;

        if (!is_array($definition)) {
            return null;
        }

        $values = $this->decode($currentJson);

        if (array_key_exists($key, $values)) {
            return null;
        }

        $normalized = $this->normalizeValue($value, (string) $definition['type']);

        if ($normalized === null) {
            return null;
        }

        $values[$key] = $normalized;

        return json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null;
    }

    public function remove(string $currentJson, string $group, string $key): ?string
    {
        if (!isset(self::DEFINITIONS[$group]) || $key === '') {
            return null;
        }

        $values = $this->decode($currentJson);
        unset($values[$key]);

        return json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
    }

    public function column(string $group): ?string
    {
        return isset(self::DEFINITIONS[$group]) ? (string) self::DEFINITIONS[$group]['column'] : null;
    }

    private function normalizeValue(string $value, string $type): string|array|null
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if ($type === 'list') {
            $items = preg_split('/[\s,]+/', $value) ?: [];
            $items = array_values(array_unique(array_filter(array_map('trim', $items))));

            return $items === [] ? null : $items;
        }

        if ($type === 'image_url' && str_starts_with($value, '/') && !str_starts_with($value, '//')) {
            return $value;
        }

        $parts = parse_url($value);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        return in_array($scheme, ['http', 'https'], true) && filter_var($value, FILTER_VALIDATE_URL)
            ? $value
            : null;
    }

    private function decode(string $json): array
    {
        if (trim($json) === '') {
            return [];
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function displayValue(mixed $value): string
    {
        if (is_array($value) && array_is_list($value)
            && count(array_filter($value, 'is_scalar')) === count($value)) {
            return implode(', ', array_map('strval', $value));
        }

        if (is_array($value) || is_object($value)) {
            return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }
}
