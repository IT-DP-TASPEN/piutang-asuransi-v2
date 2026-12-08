<?php

namespace App\Filament\Resources\InsuranceCompanies\Schemas;

use App\Models\InsuranceCompany;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class InsuranceCompanyForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('General Information')
                    ->inlineLabel()
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('code')
                            ->maxLength(255),
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255),
                        Select::make('claim_type')
                            ->label('Claim type')
                            ->options(InsuranceCompany::claimTypeOptions())
                            ->required(),
                        TextInput::make('legal_name')
                            ->label('Legal name')
                            ->maxLength(255),
                        TextInput::make('letter_recipient_name')
                            ->label('Letter recipient name')
                            ->maxLength(255),
                        Textarea::make('letter_recipient_address')
                            ->label('Letter recipient address')
                            ->columnSpanFull(),
                        TextInput::make('ckpn_weight')
                            ->label('CKPN weight (%)')
                            ->required()
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(100)
                            ->step('0.0001'),
                        Textarea::make('sla_description')
                            ->label('Description')
                            ->columnSpanFull(),
                        Toggle::make('is_active')
                            ->label('Active')
                            ->default(true)
                            ->required(),
                    ]),
                Section::make('Pengingat, kedaluwarsa dokumen & TAT pembayaran')
                    ->description('Kosongkan bila asuransi ini tidak memakai pengingat otomatis atau batas kedaluwarsa dokumen.')
                    ->inlineLabel()
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('reminder_interval_days')
                            ->label('Interval pengingat (hari)')
                            ->integer()
                            ->minValue(1)
                            ->requiredWith('reminder_last_day'),
                        TextInput::make('reminder_last_day')
                            ->label('Pengingat terakhir (hari ke-)')
                            ->integer()
                            ->minValue(1)
                            ->requiredWith('reminder_interval_days'),
                        TextInput::make('document_expiry_value')
                            ->label('Kedaluwarsa dokumen')
                            ->integer()
                            ->minValue(1)
                            ->requiredWith('document_expiry_unit'),
                        Select::make('document_expiry_unit')
                            ->label('Satuan kedaluwarsa')
                            ->options(InsuranceCompany::dayUnitOptions())
                            ->requiredWith('document_expiry_value'),
                        TextInput::make('payment_tat_value')
                            ->label('TAT pembayaran')
                            ->integer()
                            ->minValue(1)
                            ->requiredWith('payment_tat_unit'),
                        Select::make('payment_tat_unit')
                            ->label('Satuan TAT')
                            ->options(InsuranceCompany::dayUnitOptions())
                            ->requiredWith('payment_tat_value'),
                        TextInput::make('payment_tat_warning_value')
                            ->label('Peringatan TAT (sebelum overdue)')
                            ->integer()
                            ->minValue(1),
                    ]),
            ]);
    }
}
