<?php

namespace App\Filament\Resources\CkpnParameterChanges;

use App\Filament\Resources\CkpnParameterChanges\Pages\ListCkpnParameterChanges;
use App\Models\CkpnAgeBucket;
use App\Models\CkpnCalculationRule;
use App\Models\CkpnParameterChange;
use App\Models\InsuranceCompany;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class CkpnParameterChangeResource extends Resource
{
    protected static ?string $model = CkpnParameterChange::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|\UnitEnum|null $navigationGroup = 'Audit';

    protected static ?int $navigationSort = 80;

    protected static ?string $modelLabel = 'CKPN parameter change';

    protected static ?string $pluralModelLabel = 'CKPN parameter changes';

    public static function table(Table $table): Table
    {
        $subjectTypes = [
            InsuranceCompany::class => 'Insurance company',
            CkpnAgeBucket::class => 'Age bucket',
            CkpnCalculationRule::class => 'Calculation rule',
        ];

        return $table
            ->defaultSort('changed_at', 'desc')
            ->columns([
                TextColumn::make('changed_at')->dateTime()->sortable(),
                TextColumn::make('subject_type')
                    ->label('Parameter')
                    ->formatStateUsing(fn (string $state, CkpnParameterChange $record): string => ($subjectTypes[$state] ?? class_basename($state))." #{$record->subject_id}"),
                TextColumn::make('field')->searchable(),
                TextColumn::make('old_value')->placeholder('-'),
                TextColumn::make('new_value')->placeholder('-'),
                TextColumn::make('changer.name')->label('Changed by')->placeholder('System'),
            ])
            ->filters([
                SelectFilter::make('subject_type')->label('Parameter')->options($subjectTypes),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCkpnParameterChanges::route('/'),
        ];
    }
}
