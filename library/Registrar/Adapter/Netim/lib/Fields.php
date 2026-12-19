<?php

declare(strict_types=1);

namespace Netim;

final class Fields
{
    public static function translations(string $source): array
    {
        $translations = [];
        // Read only literal strings and references to previously defined translations.
        $bytes = 0;
        $name = null;
        $text = '';
        foreach (\PhpToken::tokenize($source) as $token) {
            if ($token->is([T_OPEN_TAG, T_CLOSE_TAG, T_COMMENT, T_WHITESPACE, '=', '"'])) {
                continue;
            }
            if ($name === null && $token->is(T_VARIABLE)) {
                $name = substr($token->text, 1);
                $text = '';

                continue;
            }
            if ($name !== null && $token->is(';')) {
                $bytes += strlen($text);
                if ($bytes > 2097152) {
                    throw new \RuntimeException('Netim translations too large.');
                }
                $translations[$name] = $text;
                $name = null;

                continue;
            }
            if ($name === null || strlen($text) > 65536) {
                throw new \RuntimeException('Invalid Netim translation.');
            }
            $text .= match ($token->id) {
                T_CONSTANT_ENCAPSED_STRING => stripcslashes(substr($token->text, 1, -1)),
                T_ENCAPSED_AND_WHITESPACE => stripcslashes($token->text),
                T_VARIABLE => $translations[substr($token->text, 1)] ?? '{{' . substr($token->text, 1) . '}}',
                default => throw new \RuntimeException('Unsupported translation syntax.'),
            };
        }
        foreach ($translations as &$translation) {
            $translation = trim(html_entity_decode(strip_tags(preg_replace('~<(?:br|/li|/p)\b[^>]*>~i', "\n", $translation)), ENT_QUOTES | ENT_HTML5));
        }
        unset($translation);

        return $translations;
    }

    public static function convert(array $definitions, array $translations): array
    {
        $keys = [];
        $ids = [];
        foreach ($definitions as $index => $definition) {
            $key = $definition['Key'];
            if (str_ends_with($key, '|DOM')) {
                $key = 'netim-domain-' . substr($key, 0, -4);
            } elseif (str_starts_with($key, 'netim-domain-')) {
                throw new \InvalidArgumentException('Reserved Netim field prefix.');
            }
            if (in_array($key, $keys, true)) {
                throw new \InvalidArgumentException('Duplicate Netim field identifier.');
            }
            $keys[$index] = $key;
            $ids[$definition['Id']][] = $key;
        }

        $missing = [];
        $translate = static function (string $text, string $fallback) use ($translations, &$missing): string {
            return preg_replace_callback('/{{(\w+)}}/', static function (array $match) use ($translations, &$missing, $fallback): string {
                if (!isset($translations[$match[1]])) {
                    $missing[] = $match[1];

                    return $fallback;
                }

                return $translations[$match[1]];
            }, $text);
        };

        $fields = [];
        foreach ($definitions as $index => $definition) {
            $key = $keys[$index];
            $field = [
                'key' => $key,
                'label' => $translate($definition['Name'], $key),
                'type' => $definition['Type'] === 'dropdown' ? 'select' : $definition['Type'],
                'required' => $definition['Options']['Required'] ?? false,
                'description' => $translate($definition['Description'] ?? '', ''),
            ];
            foreach (['Syntax' => 'syntax', 'Regex' => 'pattern'] as $source => $target) {
                if (isset($definition[$source])) {
                    $field[$target] = $definition[$source];
                }
            }
            foreach ($definition['Items'] ?? [] as $item) {
                $field['options'][] = [
                    'value' => $item['Value'],
                    'label' => $translate($item['Description'], $item['Value']),
                    'requires' => array_map(static fn ($id) => count($ids[$id] ?? []) === 1 ? $ids[$id][0] : throw new \InvalidArgumentException('Unknown or ambiguous Netim field reference.'), $item['Requires'] ?? []),
                ];
            }
            if (str_contains($field['description'], '{{')) {
                $missing[] = $key . ' description';
                unset($field['description']);
            }
            $fields[] = $field;
        }

        return ['fields' => $fields, 'missing' => array_values(array_unique($missing))];
    }
}
