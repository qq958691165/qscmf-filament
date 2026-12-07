<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\ResourceTools\Support;

use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * 从 Filament Resource 的 form() 推导“可安全写入”的字段白名单。
 *
 * 只有文本/数值/开关/非关系单选这类简单组件被认作可写；上传、关系/结构组件
 * （MediaPicker、FileUpload、Repeater、Builder、KeyValue、关系型 Select、TagsInput 等）
 * 一律不进入白名单——调用它们的写工具参数会被 ResourceWriteTool 拒绝。
 *
 * 计算会带上“操作 + 记录”上下文：用实际的 create/update 操作和当前记录解析表单状态，
 * 因此 disabled()/readOnly()/隐藏/不保存（isDehydrated=false）以及关系容器下的字段都会被排除；
 * 记录相关的闭包也能拿到真实记录。若某字段的校验规则无法可靠解析（抛出或非数组），
 * 该字段一律视为不可写（rules_ok=false，由调用方丢弃），绝不退化成 required/nullable 放行。
 *
 * Filament 组件只有在“有 Livewire 宿主”时才能构建表单结构与读取校验规则，因此这里用一个
 * 轻量的匿名 Livewire 组件作为 Schema 宿主（不渲染、不落盘）。
 */
final class FormFieldInspector
{
    /**
     * @return array<string, array{name: string, type: string, label: string, rules: array<int|string, mixed>, required: bool, max_length: ?int, rules_ok: bool, select: bool, form_description: ?string}>
     */
    public static function safeFields(string $resourceClass, string $operation = 'create', ?Model $record = null): array
    {
        return self::inspect($resourceClass, $operation, $record)['safe'];
    }

    /**
     * 表单上出现的全部字段名（含被排除的），用于把“被排除的字段”与“根本不存在的字段”区分开。
     *
     * @return list<string>
     */
    public static function allFieldNames(string $resourceClass, string $operation = 'create', ?Model $record = null): array
    {
        return self::inspect($resourceClass, $operation, $record)['names'];
    }

    /**
     * @return array{safe: array<string, array<string, mixed>>, names: list<string>}
     */
    public static function inspect(string $resourceClass, string $operation = 'create', ?Model $record = null): array
    {
        // 不做跨请求静态缓存：disabled()/readOnly()/hidden() 等判定可依赖当前用户、租户与记录状态，
        // 静态复用会把旧判定带到后续调用。这里每次按当前上下文重新解析（调用方再做实例级 memo）。
        $safe = [];
        $names = [];

        try {
            $harness = new class extends \Livewire\Component implements HasSchemas
            {
                use InteractsWithSchemas;

                public function render(): string
                {
                    return '';
                }
            };

            $schema = Schema::make($harness);

            try {
                $schema->model($resourceClass::getModel());
            } catch (Throwable) {
                // 模型解析失败不阻断；后续按组件自身能力降级。
            }

            $schema->operation($operation);

            if ($record instanceof Model) {
                $schema->record($record);
            }

            $schema = $resourceClass::form($schema);
        } catch (Throwable) {
            return ['safe' => [], 'names' => []];
        }

        self::collect($schema, $safe, $names, false);

        return ['safe' => $safe, 'names' => array_values(array_unique($names))];
    }

    /**
     * 递归收集字段：进入关系/结构容器时整棵子树跳过（其下字段不受支持，也不保存到主模型）。
     *
     * @param  array<string, array<string, mixed>>  $safe
     * @param  list<string>  $names
     */
    private static function collect(Schema $schema, array &$safe, array &$names, bool $excluded): void
    {
        foreach ($schema->getComponents(withActions: false, withHidden: false) as $component) {
            if (! is_object($component)) {
                continue;
            }

            $name = method_exists($component, 'getName') ? (string) $component->getName() : '';
            $isField = method_exists($component, 'getValidationRules') && method_exists($component, 'getName');

            if ($isField && $name !== '') {
                $names[] = $name;

                if (! $excluded) {
                    $descriptor = self::describe($name, $component);

                    if ($descriptor !== null) {
                        $safe[$name] = $descriptor;
                    }
                }
            }

            $childExcluded = $excluded || self::isStructuralContainer($component);

            if (method_exists($component, 'getChildSchemas')) {
                foreach ($component->getChildSchemas(false) as $child) {
                    if ($child instanceof Schema) {
                        self::collect($child, $safe, $names, $childExcluded);
                    }
                }
            }
        }
    }

    /**
     * 关系/结构容器：其下字段属于关系或嵌套结构，不能作为主模型的标量写字段。
     */
    private static function isStructuralContainer(object $component): bool
    {
        if ($component instanceof \Filament\Forms\Components\Repeater
            || $component instanceof \Filament\Forms\Components\Builder
            || $component instanceof \Filament\Forms\Components\KeyValue) {
            return true;
        }

        if (method_exists($component, 'getRelationshipName')) {
            try {
                if ($component->getRelationshipName() !== null) {
                    return true;
                }
            } catch (Throwable) {
                // 无法解析关系名时按“关系容器”保守处理。
                return true;
            }
        }

        return false;
    }

    /**
     * 组件级“当前不可写”判定：disabled / readOnly / hidden / 不保存的组件一律不写。
     */
    private static function isUnwritable(object $component): bool
    {
        foreach (['isDisabled', 'isReadOnly', 'isHidden'] as $method) {
            if (! method_exists($component, $method)) {
                continue;
            }

            try {
                if ((bool) $component->{$method}()) {
                    return true;
                }
            } catch (Throwable) {
                // 无法求值即按不可写处理，避免把状态不确定的组件放行。
                return true;
            }
        }

        if (method_exists($component, 'isDehydrated')) {
            try {
                if (! (bool) $component->isDehydrated()) {
                    return true;
                }
            } catch (Throwable) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null  null = 不可写（被排除或非白名单组件）
     */
    private static function describe(string $name, object $component): ?array
    {
        if (self::isUnwritable($component)) {
            return null;
        }

        $type = self::typeFor($component);

        if ($type === null) {
            return null;
        }

        $rulesOk = true;

        try {
            $rules = $component->getValidationRules();

            if (! is_array($rules)) {
                $rules = [];
                $rulesOk = false;
            }
        } catch (Throwable) {
            $rules = [];
            $rulesOk = false;
        }

        if ($type === 'string' && self::hasRule($rules, 'integer')) {
            $type = 'integer';
        } elseif ($type === 'string' && self::hasRule($rules, 'numeric')) {
            $type = 'number';
        }

        if ($component instanceof Select) {
            $candidate = self::selectInRule($component);

            if (! $candidate['ok']) {
                // 无法可靠解析候选值/禁用状态的单选字段：整字段视为不可写（由调用方丢弃）。
                $rulesOk = false;
            } elseif ($candidate['rule'] !== null) {
                $rules[] = $candidate['rule'];
            }
        }

        $required = false;

        try {
            if (method_exists($component, 'isRequired')) {
                $required = (bool) $component->isRequired();
            }
        } catch (Throwable) {
            $required = false;
        }

        if (! $required) {
            $required = self::hasRule($rules, 'required');
        }

        $maxLength = null;

        try {
            if (method_exists($component, 'getMaxLength')) {
                $max = $component->getMaxLength();
                $maxLength = is_numeric($max) ? (int) $max : null;
            }
        } catch (Throwable) {
            $maxLength = null;
        }

        $label = $name;

        try {
            if (method_exists($component, 'getLabel')) {
                $candidate = $component->getLabel();
                if (is_string($candidate) && trim($candidate) !== '') {
                    $label = $candidate;
                }
            }
        } catch (Throwable) {
            $label = $name;
        }

        return [
            'name' => $name,
            'type' => $type,
            'label' => $label,
            'rules' => $rules,
            'required' => $required,
            'max_length' => $maxLength,
            'rules_ok' => $rulesOk,
            'select' => $component instanceof Select,
            'form_description' => self::formDescription($component),
        ];
    }

    /**
     * Filament 的 helperText() 落在 below_content 子 Schema 的 Text 组件里；取不到一律视为无描述。
     * 只读取 helperText，不用 placeholder / hint，避免把输入示例误当成字段说明。
     */
    private static function formDescription(object $component): ?string
    {
        if (! method_exists($component, 'getChildSchema')) {
            return null;
        }

        try {
            $schema = $component->getChildSchema('below_content');

            if ($schema === null) {
                return null;
            }

            $parts = [];

            foreach ($schema->getComponents() as $child) {
                if (! $child instanceof \Filament\Schemas\Components\Text) {
                    continue;
                }

                $content = $child->getContent();

                if ($content instanceof \Illuminate\Contracts\Support\Htmlable) {
                    $content = $content->toHtml();
                }

                if (is_string($content) && trim($content) !== '') {
                    $parts[] = $content;
                }
            }

            return $parts === [] ? null : implode(' ', $parts);
        } catch (Throwable) {
            return null;
        }
    }

    private static function typeFor(object $component): ?string
    {
        if ($component instanceof Toggle || $component instanceof Checkbox) {
            return 'boolean';
        }

        if ($component instanceof Textarea || $component instanceof RichEditor) {
            return 'string';
        }

        if ($component instanceof DateTimePicker) {
            return 'string';
        }

        if ($component instanceof TextInput) {
            return 'string';
        }

        if ($component instanceof Select) {
            try {
                if (method_exists($component, 'isMultiple') && $component->isMultiple()) {
                    return null;
                }

                if (method_exists($component, 'getRelationshipName') && $component->getRelationshipName() !== null) {
                    return null;
                }
            } catch (Throwable) {
                return null;
            }

            return 'string';
        }

        return null;
    }

    /**
     * 为单选 Select 生成候选值校验规则。
     *
     * Filament 的 in 校验依赖组件“当前状态”，表单未填入本次输入时状态为空，就不会生成候选校验，
     * 普通 Select 可能退化成仅字符串校验。这里按组件声明的 options()（含分组/枚举）解析全部候选值，
     * 并按禁用状态剔除不可选值，生成 Rule::in；无法可靠解析候选或禁用状态时返回 ok=false，由调用方整字段排除。
     *
     * @return array{ok: bool, rule: mixed}
     */
    private static function selectInRule(Select $component): array
    {
        try {
            $options = $component->getOptions();
        } catch (Throwable) {
            return ['ok' => false, 'rule' => null];
        }

        if (! is_array($options)) {
            return ['ok' => false, 'rule' => null];
        }

        $flat = [];

        foreach ($options as $value => $label) {
            if (is_array($label)) {
                foreach ($label as $groupedValue => $groupedLabel) {
                    $flat[$groupedValue] = $groupedLabel;
                }

                continue;
            }

            $flat[$value] = $label;
        }

        if ($flat === []) {
            return ['ok' => false, 'rule' => null];
        }

        $hasDisabled = false;

        try {
            $hasDisabled = method_exists($component, 'hasDisabledOptions') && (bool) $component->hasDisabledOptions();
        } catch (Throwable) {
            return ['ok' => false, 'rule' => null];
        }

        $allowed = [];

        foreach ($flat as $value => $label) {
            if ($hasDisabled) {
                try {
                    $labelArg = is_string($label) || $label instanceof \Illuminate\Contracts\Support\Htmlable
                        ? $label
                        : (string) $value;

                    if ($component->isOptionDisabled($value, $labelArg)) {
                        continue;
                    }
                } catch (Throwable) {
                    return ['ok' => false, 'rule' => null];
                }
            }

            $allowed[] = $value;
        }

        if ($allowed === []) {
            return ['ok' => false, 'rule' => null];
        }

        return ['ok' => true, 'rule' => Rule::in($allowed)];
    }

    /**
     * @param  array<int|string, mixed>  $rules
     */
    private static function hasRule(array $rules, string $needle): bool
    {
        foreach ($rules as $rule) {
            if (is_string($rule) && strtolower(trim($rule)) === $needle) {
                return true;
            }

            if (is_string($rule) && str_starts_with(strtolower(trim($rule)), $needle.':')) {
                return true;
            }
        }

        return false;
    }
}
