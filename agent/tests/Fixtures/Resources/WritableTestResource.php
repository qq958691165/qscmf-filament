<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources;

use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Packstub\Agents\Concerns\InteractsWithAgent;
use Packstub\Agents\Contracts\AgentResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\WritableItem;

final class WritableTestResource extends Resource implements AgentResource
{
    use InteractsWithAgent;

    protected static ?string $model = WritableItem::class;

    /** 测试开关：为 true 时 table() 抛错，模拟“可见列无法初始化 → 空可见列”。 */
    public static bool $breakTable = false;

    /** 测试开关：指定后资源查询走该命名连接（模拟 getEloquentQuery() 使用独立连接，与模型默认连接不同）。 */
    public static ?string $queryConnectionOverride = null;

    /**
     * 测试开关：非 null 时资源查询使用显式投影。
     *  - 'mask'    ：select id + 'public-title' AS title 且 status='draft'（显式 AS 别名）
     *  - 'implicit'：select id + 'public-title' title 且 status='draft'（SQLite 隐式别名，无 AS）
     *  - 'no_key'  ：只投影 'public-title' AS title（不含主键）
     *  - 'scope'   ：把同一投影与 status='draft' 放进 withGlobalScope()
     *  - 'raw'     ：单条 selectRaw("writable_items.id, 'public-title' title")（多顶层列 + status='draft'）
     *  - 'raw_backslash'：单条 selectRaw("'public\' AS title, writable_items.id")（SQLite 反斜杠结尾字符串 + 多列）
     */
    public static ?string $projectionOverride = null;

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        $override = static::$queryConnectionOverride;

        if ($override !== null) {
            $model = $query->getModel()->setConnection($override);
            $query = $model->newQuery();
        }

        if (static::$projectionOverride === 'identity') {
            // MySQL RR 回归：显式投影真实 title，能够观察旧 read view。
            $query->select('id', 'title')->where('status', 'draft');
        } elseif (static::$projectionOverride === 'mask') {
            $query->select('id', \Illuminate\Support\Facades\DB::raw("'public-title' AS title"))
                ->where('status', 'draft');
        } elseif (static::$projectionOverride === 'implicit') {
            // SQLite 支持的隐式别名（无 AS）：SQL 仍产生 title 列。
            $query->select('id', \Illuminate\Support\Facades\DB::raw("'public-title' title"))
                ->where('status', 'draft');
        } elseif (static::$projectionOverride === 'no_key') {
            $query->select(\Illuminate\Support\Facades\DB::raw("'public-title' AS title"))
                ->where('status', 'draft');
        } elseif (static::$projectionOverride === 'scope') {
            // 投影与过滤放进 Eloquent 全局作用域：作用域在查询执行期（applyScopes）才应用。
            $query->withGlobalScope('projection_scope', new class implements \Illuminate\Database\Eloquent\Scope
            {
                public function apply(Builder $builder, \Illuminate\Database\Eloquent\Model $model): void
                {
                    $builder->select('id')
                        ->selectRaw("'public-title' AS title")
                        ->where($model->getTable().'.status', 'draft');
                }
            });
        } elseif (static::$projectionOverride === 'raw') {
            // 单条 selectRaw 内包含多个顶层列（SQLite 隐式别名，无 AS）+ 过滤：
            // 验证投影解析按顶层逗号拆列，版本子查询与空页 columns 元数据都不丢主键。
            $query->selectRaw("writable_items.id, 'public-title' title")
                ->where('status', 'draft');
        } elseif (static::$projectionOverride === 'raw_backslash') {
            // SQLite 字符串以反斜杠结尾（'public\'）：反斜杠为普通字符，不得吞掉结束引号。
            $query->selectRaw("'public\\' AS title, writable_items.id")
                ->where('status', 'draft');
        }

        return $query;
    }

    public static function agentKey(): string
    {
        return 'writable-items';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            // slug 不进后台表格列：验证 write_fields_include 显式点名后仍能进入可写白名单。
            TextInput::make('slug')
                ->label('Slug')
                ->required()
                ->maxLength(120)
                ->unique(ignoreRecord: true),
            TextInput::make('display_name')
                ->label('显示名'),
            TextInput::make('alt_only'),
            TextInput::make('body.detail'),
            TextInput::make('category'),
            TextInput::make('title')
                ->label('标题')
                ->helperText('文章标题 <b>必填</b>')
                ->required()
                ->maxLength(255),
            Textarea::make('body')
                ->label('正文'),
            TextInput::make('quantity')
                ->label('数量')
                ->numeric(),
            Toggle::make('is_active')
                ->label('启用'),
            Select::make('status')
                ->label('状态')
                ->options(['draft' => '草稿', 'live' => '已发布'])
                ->required(),
            // 可选单选：验证空白值按契约归一为 null（Rule::in 会跳过空白值，需在载荷层处理）。
            Select::make('opt_status')
                ->label('可选状态')
                ->options(['on' => '开', 'off' => '关']),
            // 唯一字段：验证 update 时 unique(ignoreRecord) 会忽略当前记录。
            TextInput::make('sku')
                ->label('编码')
                ->helperText('SKU 需全局唯一')
                ->maxLength(50)
                ->unique(ignoreRecord: true),
            // 仅在编辑页禁用：create 可写、edit 不可写（验证按 Filament 'edit' 上下文解析）。
            TextInput::make('edit_locked')
                ->label('编辑锁定')
                ->disabledOn('edit'),
            // 候选值无法解析的单选：应被排除出可写白名单（fail-closed）。
            Select::make('dyn_status')
                ->label('动态状态')
                ->options(static function (): array {
                    throw new \RuntimeException('options unavailable');
                }),
            // 禁用字段：应被可写白名单排除。
            TextInput::make('locked')
                ->label('锁定字段')
                ->disabled(),
            // 敏感字段：模型中 hidden，应被排除。
            TextInput::make('secret')
                ->label('密钥'),
            // 关系型 Select：应被排除。
            Select::make('category_id')
                ->label('分类')
                ->relationship('category', 'name'),
            // 上传字段：应被排除。
            FileUpload::make('attachment')
                ->label('附件'),
            // 不在 fillable 中的字段：应被排除。
            TextInput::make('not_fillable')
                ->label('只读字段'),
        ]);
    }

    public static function table(Table $table): Table
    {
        if (static::$breakTable) {
            throw new \RuntimeException('table unavailable');
        }

        return $table->columns([
            TextColumn::make('title')->label('标题'),
            TextColumn::make('body')->label('正文'),
            TextColumn::make('quantity')->label('数量'),
            TextColumn::make('is_active')->label('启用'),
            TextColumn::make('status')->label('状态'),
            TextColumn::make('opt_status')->label('可选状态'),
            TextColumn::make('sku')->label('编码'),
            TextColumn::make('edit_locked')->label('编辑锁定'),
            TextColumn::make('dyn_status')->label('动态状态'),
            TextColumn::make('locked')->label('锁定字段'),
        ]);
    }
}
