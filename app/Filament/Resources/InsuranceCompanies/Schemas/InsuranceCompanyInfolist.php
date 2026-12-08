<?php

namespace App\Filament\Resources\InsuranceCompanies\Schemas;

use App\Models\InsuranceCompany;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class InsuranceCompanyInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Insurance company')
                ->inlineLabel()
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('name'),
                    TextEntry::make('claim_type')->badge(),
                    TextEntry::make('legal_name'),
                    TextEntry::make('letter_recipient_name'),
                    TextEntry::make('letter_recipient_address')->columnSpanFull(),
                    TextEntry::make('ckpn_weight')->suffix('%'),
                    TextEntry::make('is_active')->label('Active')->badge(),
                ]),
            Section::make('Pengingat, kedaluwarsa dokumen & TAT pembayaran')
                ->inlineLabel()
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('reminder_interval_days')
                        ->label('Pengingat')
                        ->state(fn (InsuranceCompany $record): string => $record->hasReminderConfig()
                            ? "Setiap {$record->reminder_interval_days} hari s.d. hari ke-{$record->reminder_last_day}"
                            : 'Tidak ada'),
                    TextEntry::make('document_expiry_value')
                        ->label('Kedaluwarsa dokumen')
                        ->state(fn (InsuranceCompany $record): string => self::days($record->document_expiry_value, $record->document_expiry_unit)),
                    TextEntry::make('payment_tat_value')
                        ->label('TAT pembayaran')
                        ->state(fn (InsuranceCompany $record): string => self::days($record->payment_tat_value, $record->payment_tat_unit)),
                    TextEntry::make('payment_tat_warning_value')
                        ->label('Peringatan TAT')
                        ->state(fn (InsuranceCompany $record): string => self::days($record->payment_tat_warning_value, $record->payment_tat_unit)),
                ]),
        ]);
    }

    private static function days(?int $value, ?string $unit): string
    {
        if (! $value) {
            return 'Tidak ada';
        }

        return $value.' '.strtolower(InsuranceCompany::dayUnitOptions()[$unit] ?? 'hari');
    }
}
