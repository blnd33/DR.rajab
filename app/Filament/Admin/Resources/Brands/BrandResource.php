<?php

namespace App\Filament\Admin\Resources\Brands;

use App\Enums\Specialty;
use App\Filament\Admin\Resources\Brands\Pages\ManageBrands;
use App\Models\Brand;
use App\Support\Locale\Display;
use BackedEnum;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class BrandResource extends Resource
{
    protected static ?string $model = Brand::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?int $navigationSort = 30;

    public static function getNavigationGroup(): ?string
    {
        return __('Catalog');
    }

    public static function getModelLabel(): string
    {
        return __('Brand');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Brands');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name')->label(__('Name'))->required()->maxLength(120)->unique(ignoreRecord: true),
            TextInput::make('country')->label(__('Country'))->maxLength(64),
            // Items list → specialty → company (→ the companies inside it) → Hip / Knee / Shoulder…
            CheckboxList::make('specialties')->label(__('Works in'))->options(Specialty::options())->columns(2)
                ->helperText(__('The Items list shows the company under these specialties.')),
            Select::make('parent_id')->label(__('Part of company'))->native(false)->searchable()
                ->options(fn (?Brand $record) => Brand::query()->whereNull('parent_id')->when($record, fn ($q) => $q->whereKeyNot($record->id))->orderBy('name')->pluck('name', 'id')->all())
                ->placeholder(__('None'))
                ->helperText(__('E.g. LimaCorporate is part of ENOVIS: the Items list shows it inside ENOVIS.')),
            TextInput::make('sort')->label(__('Order'))->numeric()->integer()->minValue(0)->default(0),
            Toggle::make('is_active')->label(__('Active'))->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount('products')->with('parent'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label(__('Name'))->sortable()->searchable(),
                TextColumn::make('parent.name')->label(__('Part of company'))->placeholder('—'),
                TextColumn::make('specialties')->label(__('Works in'))->badge()->placeholder('—')
                    ->formatStateUsing(fn ($state) => Specialty::tryFrom((string) $state)?->getLabel() ?? $state),
                TextColumn::make('country')->label(__('Country'))->toggleable(),
                TextColumn::make('products_count')->label(__('Products'))->alignEnd()->formatStateUsing(fn ($state) => Display::number($state)),
                IconColumn::make('is_active')->label(__('Active'))->boolean(),
            ])
            ->filters([TernaryFilter::make('is_active')->label(__('Active'))->default(true)])
            ->recordActions([EditAction::make()])
            ->headerActions([CreateAction::make()])
            ->emptyStateHeading(__('No brands yet'));
    }

    public static function getPages(): array
    {
        return ['index' => ManageBrands::route('/')];
    }
}
