<?php

namespace App\Filament\Resources\InsuranceReceivables\Tables;

use App\Models\InsuranceReceivable;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class InsuranceReceivablesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('branch_code')
                    ->label('Branch')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('loan_account_number')
                    ->label('Loan account')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('customer_name')
                    ->label('Customer')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('origin_type')
                    ->label('Origin')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => InsuranceReceivable::originTypeOptions()[$state] ?? (string) $state)
                    ->sortable(),
                TextColumn::make('insuranceCompany.name')
                    ->label('Insurance')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('claimStatus.name')
                    ->label('Claim status')
                    ->badge()
                    ->sortable(),
                TextColumn::make('loan_outstanding')
                    ->label('Outstanding')
                    ->money('IDR', 0, 'id_ID')
                    ->sortable(),
                TextColumn::make('remaining_receivable_amount')
                    ->label('Remaining')
                    ->money('IDR', 0, 'id_ID')
                    ->sortable(),
                TextColumn::make('workflow_status')
                    ->label('Workflow')
                    ->badge()
                    ->sortable(),
                TextColumn::make('system_status')
                    ->label('System')
                    ->badge()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('branch_office_id')
                    ->label('Branch')
                    ->relationship('branchOffice', 'branch_name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('insurance_company_id')
                    ->label('Insurance company')
                    ->relationship('insuranceCompany', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('claim_status_id')
                    ->label('Claim status')
                    ->relationship('claimStatus', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('origin_type')
                    ->label('Origin')
                    ->options(InsuranceReceivable::originTypeOptions()),
                SelectFilter::make('workflow_status')
                    ->label('Workflow status')
                    ->options(InsuranceReceivable::workflowStatusOptions())
                    ->multiple(),
                SelectFilter::make('system_status')
                    ->label('System status')
                    ->options(InsuranceReceivable::systemStatusOptions()),
                Filter::make('accounting_follow_up_open')
                    ->label('Accounting follow-up open')
                    ->query(fn (Builder $query): Builder => $query->accountingFollowUpOpen()),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make()
                    ->visible(fn (InsuranceReceivable $record): bool => auth()->user()?->can('update', $record) ?? false),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
