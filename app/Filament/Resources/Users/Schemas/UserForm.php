<?php

namespace App\Filament\Resources\Users\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Hash;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('User Details')
                    ->inlineLabel()
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('email')
                            ->email()
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        TextInput::make('phone_number')
                            ->label('WhatsApp Number')
                            ->tel()
                            ->placeholder('628xxxxxxxxxx')
                            ->helperText('KC claim notifications are sent here. 0812… and +62 812… are saved as 62812….')
                            // Validate and save the normalised number, so 0812… and 62812… collide on the unique column.
                            ->mutateStateForValidationUsing(fn (?string $state): ?string => self::normalisePhoneNumber($state))
                            ->dehydrateStateUsing(fn (?string $state): ?string => self::normalisePhoneNumber($state))
                            ->regex('/^62\d{8,13}$/')
                            ->validationMessages(['regex' => 'Use an Indonesian mobile number, e.g. 628123456789.'])
                            ->unique(ignoreRecord: true),
                        TextInput::make('username')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        Select::make('branch_office_id')
                            ->relationship(
                                'branchOffice',
                                'branch_name',
                                fn ($query) => $query->where('is_active', true)->orderBy('branch_code'),
                            )
                            ->required(),
                        Select::make('roles')
                            // Only a super_admin may grant super_admin; Filament rejects options outside this query.
                            ->relationship(
                                'roles',
                                'name',
                                fn (Builder $query) => auth()->user()?->hasRole('super_admin')
                                    ? $query
                                    : $query->where('name', '!=', 'super_admin'),
                            )
                            ->multiple()
                            ->preload()
                            ->searchable(),
                        TextInput::make('password')
                            ->password()
                            ->revealable()
                            ->label('Password')
                            ->minLength(8)
                            ->required(fn (string $context) => $context === 'create')
                            ->confirmed()
                            ->dehydrated(fn ($state) => filled($state))
                            ->dehydrateStateUsing(fn ($state) => Hash::make($state)),
                        TextInput::make('password_confirmation')
                            ->password()
                            ->revealable()
                            ->label('Confirm Password')
                            ->required(fn (string $context) => $context === 'create')
                            ->dehydrated(false),
                    ]),
            ]);
    }

    public static function normalisePhoneNumber(?string $phone): ?string
    {
        // Only separators are stripped, so input like 'abc' fails validation instead of erasing the number.
        $phone = preg_replace('/[\s\-().+]/', '', (string) $phone);

        return $phone === '' ? null : preg_replace('/^0/', '62', $phone);
    }
}
