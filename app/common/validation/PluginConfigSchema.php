<?php
declare(strict_types=1);

namespace app\common\validation;

use LogicException;

/** 插件表单的声明约束。配置默认值、条件值与用户提交值使用同一套类型。 */
final class PluginConfigSchema
{
    private const TYPES = ['input', 'textarea', 'number', 'select', 'list', 'switch', 'upload'];
    private const ATTRIBUTES = [
        'type', 'field', 'title', 'validate', 'value', 'options', 'secret',
        'help', 'visible_when', 'placeholder', 'rows',
    ];

    /** @param list<array<string,mixed>> $schema 仅接受已安装代码的字段声明。 */
    public static function validate(array $schema): void
    {
        if (!array_is_list($schema) || count($schema) > 128) {
            throw new LogicException('插件配置须为字段列表');
        }
        $fields = [];
        foreach ($schema as $field) {
            if (!is_array($field) || !is_string($field['field'] ?? null)
                || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $field['field']) || isset($fields[$field['field']])) {
                throw new LogicException('插件字段名称无效或重复');
            }
            self::validateField($field);
            $fields[$field['field']] = $field;
        }
        // 收齐所有字段再解析引用，不限制字段的声明顺序。
        foreach ($fields as $name => $field) {
            if (array_key_exists('visible_when', $field)) {
                self::validateCondition($name, $field['visible_when'], $fields);
            }
        }
    }

    private static function validateField(array $field): void
    {
        $type = $field['type'] ?? null;
        if (!in_array($type, self::TYPES, true) || !is_string($field['title'] ?? null)
            || trim($field['title']) === '' || !is_array($field['validate'] ?? null)
            || array_diff(array_keys($field), self::ATTRIBUTES)) {
            throw new LogicException('插件字段声明无效：' . $field['field']);
        }
        if (array_key_exists('secret', $field) && (!is_bool($field['secret'])
            || ($field['secret'] && !in_array($type, ['input', 'textarea'], true)))) {
            throw new LogicException('秘密参数只支持文本字段');
        }
        foreach (['help', 'placeholder'] as $key) {
            if (array_key_exists($key, $field) && (!is_string($field[$key])
                || !mb_check_encoding($field[$key], 'UTF-8') || strlen($field[$key]) > 4096)) {
                throw new LogicException('插件字段说明必须为有界纯文本');
            }
        }
        if (array_key_exists('rows', $field) && (!in_array($type, ['textarea', 'list'], true)
            || !is_int($field['rows']) || $field['rows'] < 2 || $field['rows'] > 20)) {
            throw new LogicException('插件文本域行数无效');
        }
        if ($type === 'select') {
            self::validateOptions($field['options'] ?? null);
        } elseif (array_key_exists('options', $field)) {
            throw new LogicException('只有选择框允许声明选项');
        }
        if (array_key_exists('value', $field) && (!self::typedValue($type, $field['value'])
            || ($type === 'select' && !in_array($field['value'], array_column($field['options'], 'value'), true)))) {
            throw new LogicException('插件默认值类型或选项无效');
        }
    }

    private static function validateOptions(mixed $options): void
    {
        if (!is_array($options) || !array_is_list($options) || !$options || count($options) > 100) {
            throw new LogicException('插件选项须为非空列表');
        }
        $seen = [];
        foreach ($options as $option) {
            if (!is_array($option) || count($option) !== 2 || !is_string($option['value'] ?? null)
                || !is_string($option['label'] ?? null) || isset($seen[$option['value']])) {
                throw new LogicException('插件选项值须为唯一字符串');
            }
            $seen[$option['value']] = true;
        }
    }

    private static function validateCondition(string $name, mixed $condition, array $fields): void
    {
        $key = is_array($condition) ? ($condition['field'] ?? null) : null;
        $source = is_string($key) ? ($fields[$key] ?? null) : null;
        if (!$source || $key === $name || count($condition) !== 2 || ($source['secret'] ?? false)
            || isset($source['visible_when']) || array_key_exists('value', $condition) === array_key_exists('in', $condition)) {
            throw new LogicException('插件显示条件须引用无条件、非秘密字段，并声明 value 或 in');
        }
        $values = array_key_exists('value', $condition) ? [$condition['value']] : $condition['in'];
        if (!is_array($values) || !array_is_list($values) || !$values || count($values) > 100) {
            throw new LogicException('插件显示条件集合无效');
        }
        foreach ($values as $value) {
            if (!self::typedValue($source['type'], $value)) {
                throw new LogicException('插件显示条件比较值类型须一致');
            }
        }
    }

    /** 已核验 schema 的字段条件；保存校验和上传材料解析共用，不删除隐藏字段的值。 */
    public static function isVisible(array $field, array $values): bool
    {
        $condition = $field['visible_when'] ?? null;
        return $condition === null ||
            in_array(
                $values[$condition['field']] ?? null,
                array_key_exists('value', $condition) ? [$condition['value']] : $condition['in'],
                true,
            );
    }

    /** schema 默认值与提交值共用的 JSON 类型约定；缺失由必填规则处理，不把 null 转成空字符串。 */
    public static function typedValue(string $type, mixed $value): bool
    {
        return match ($type) {
            'number' => is_int($value),
            'switch' => is_bool($value),
            'list' => self::isTextList($value),
            default => is_string($value) && mb_check_encoding($value, 'UTF-8'),
        };
    }

    private static function isTextList(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 100) {
            return false;
        }
        foreach ($value as $item) {
            if (!is_string($item) || $item === '' || strlen($item) > 128 || !mb_check_encoding($item, 'UTF-8')) {
                return false;
            }
        }
        return true;
    }

    /** 插件声明比较忽略对象键顺序，字段和选项列表保持顺序；不比较运行中的配置值。 */
    public static function equals(array $expected, mixed $stored): bool
    {
        return is_array($stored) && self::sorted($expected) === self::sorted($stored);
    }

    private static function sorted(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sorted($item);
            }
        }
        return $value;
    }
}
