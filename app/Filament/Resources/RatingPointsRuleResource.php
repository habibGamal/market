<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RatingPointsRuleResource\Pages;
use App\Models\Brand;
use App\Models\Category;
use App\Models\RatingPointsRule;
use BezhanSalleh\FilamentShield\Contracts\HasShieldPermissions;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;

class RatingPointsRuleResource extends Resource implements HasShieldPermissions
{
    protected static ?string $model = RatingPointsRule::class;

    protected static ?string $navigationGroup = 'إدارة المبيعات';

    protected static ?string $navigationIcon = 'heroicon-o-star';

    protected static ?string $modelLabel = 'قاعدة نقاط';

    protected static ?string $pluralModelLabel = 'قواعد نقاط التقييم';

    protected static ?int $navigationSort = 5;

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('بيانات القاعدة')
                    ->description('أولوية التطبيق: قاعدة العلامة التجارية ثم الفئة المباشرة ثم أقرب فئة رئيسية ثم النسبة الافتراضية.')
                    ->schema([
                        Forms\Components\Select::make('ruleable_type')
                            ->label('نوع العنصر')
                            ->options([
                                Brand::class => 'علامة تجارية',
                                Category::class => 'فئة',
                            ])
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (Forms\Set $set) => $set('ruleable_id', null)),

                        Forms\Components\Select::make('ruleable_id')
                            ->label('العنصر المستهدف')
                            ->options(fn (Forms\Get $get): array => match ($get('ruleable_type')) {
                                Brand::class => Brand::query()->orderBy('name')->pluck('name', 'id')->all(),
                                Category::class => Category::query()->orderBy('name')->pluck('name', 'id')->all(),
                                default => [],
                            })
                            ->searchable()
                            ->preload()
                            ->required()
                            ->disabled(fn (Forms\Get $get): bool => blank($get('ruleable_type')))
                            ->unique(
                                table: RatingPointsRule::class,
                                column: 'ruleable_id',
                                ignoreRecord: true,
                                modifyRuleUsing: fn (Unique $rule, Forms\Get $get) => $rule->where('ruleable_type', $get('ruleable_type')),
                            )
                            ->validationMessages([
                                'unique' => 'توجد قاعدة نقاط مسجلة مسبقاً لهذا العنصر.',
                            ]),

                        Forms\Components\TextInput::make('points_percent')
                            ->label('نسبة النقاط (%)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(100)
                            ->step(0.01)
                            ->suffix('%')
                            ->required()
                            ->helperText('أدخل 0 لاستثناء هذا العنصر من اكتساب النقاط.'),

                        Forms\Components\Toggle::make('is_active')
                            ->label('نشط')
                            ->default(true)
                            ->required()
                            ->inline(false),

                        Forms\Components\DateTimePicker::make('starts_at')
                            ->label('تاريخ البدء')
                            ->nullable(),

                        Forms\Components\DateTimePicker::make('ends_at')
                            ->label('تاريخ الانتهاء')
                            ->nullable()
                            ->afterOrEqual('starts_at'),

                        Forms\Components\Textarea::make('description')
                            ->label('وصف القاعدة')
                            ->maxLength(1000)
                            ->rows(3)
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('ruleable'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('ruleable_type')
                    ->label('النوع')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        Brand::class => 'علامة تجارية',
                        Category::class => 'فئة',
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        Brand::class => 'primary',
                        Category::class => 'info',
                        default => 'gray',
                    })
                    ->sortable(),

                Tables\Columns\TextColumn::make('ruleable.name')
                    ->label('العنصر المستهدف')
                    ->placeholder('-')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->whereHasMorph(
                            'ruleable',
                            [Brand::class, Category::class],
                            fn (Builder $q) => $q->where('name', 'like', "%{$search}%"),
                        );
                    }),

                Tables\Columns\TextColumn::make('points_percent')
                    ->label('نسبة النقاط')
                    ->formatStateUsing(fn ($state): string => number_format((float) $state, 2) . '%')
                    ->badge()
                    ->color(fn ($state): string => (float) $state === 0.0 ? 'danger' : 'success')
                    ->sortable(),

                Tables\Columns\ToggleColumn::make('is_active')
                    ->label('نشط')
                    ->sortable(),

                Tables\Columns\TextColumn::make('starts_at')
                    ->label('تاريخ البدء')
                    ->dateTime('Y-m-d h:i A')
                    ->placeholder('-')
                    ->sortable(),

                Tables\Columns\TextColumn::make('ends_at')
                    ->label('تاريخ الانتهاء')
                    ->dateTime('Y-m-d h:i A')
                    ->placeholder('-')
                    ->sortable(),

                Tables\Columns\TextColumn::make('description')
                    ->label('الوصف')
                    ->limit(40)
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('updated_at')
                    ->label('آخر تحديث')
                    ->dateTime('Y-m-d h:i A')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('ruleable_type')
                    ->label('النوع')
                    ->options([
                        Brand::class => 'علامة تجارية',
                        Category::class => 'فئة',
                    ]),

                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('الحالة'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRatingPointsRules::route('/'),
            'create' => Pages\CreateRatingPointsRule::route('/create'),
            'edit' => Pages\EditRatingPointsRule::route('/{record}/edit'),
        ];
    }

    public static function getPermissionPrefixes(): array
    {
        return [
            'view',
            'view_any',
            'create',
            'update',
            'delete',
            'delete_any',
        ];
    }
}
