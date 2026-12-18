<?php

namespace App\Filament\Resources\SoloLand\Actions;

use App\Services\RateSheets\RateSheetImporter;
use App\Services\RateSheets\RateSheetImportException;
use App\Services\RateSheets\RateSheetImportResult;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * «Importa quote»: un PDF, un clic, esito con conteggi e anomalie.
 * Trova o crea (non attivi) destinazione, hotel e camere del listino.
 */
class ImportRatesAction
{
    public static function make(): Action
    {
        return Action::make('importRates')
            ->label('Importa quote')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->modalHeading('Importa quote da listino PDF')
            ->modalDescription('Destinazione, hotel e camere del listino vengono trovati o creati (non attivi). Niente va in vendita finché non pubblichi.')
            ->modalSubmitActionLabel('Importa')
            ->schema([
                FileUpload::make('file')
                    ->label('Listino PDF')
                    ->acceptedFileTypes(['application/pdf'])
                    ->maxSize(10240)
                    ->storeFiles(false)
                    ->required(),
            ])
            ->action(function (array $data, RateSheetImporter $importer): void {
                /** @var TemporaryUploadedFile $file */
                $file = Arr::first(Arr::wrap($data['file']));

                try {
                    $result = $importer->importCreatingHotel($file->getRealPath(), $file->getClientOriginalName(), auth()->user());
                } catch (RateSheetImportException $e) {
                    Notification::make()->danger()->title('Import non eseguito')->body($e->getMessage())->persistent()->send();

                    return;
                } finally {
                    $file->delete();
                }

                static::notify($result);
            });
    }

    private static function notify(RateSheetImportResult $result): void
    {
        $sheet = $result->sheet;

        if ($result->duplicate) {
            Notification::make()->warning()
                ->title('Listino già importato')
                ->body("Stesso file importato il {$sheet->imported_at->format('d/m/Y H:i')}: nessuna modifica.")
                ->send();

            return;
        }

        $anomalies = $sheet->anomalies ?? [];
        Notification::make()->success()
            ->title('Listino importato, non pubblicato')
            ->body(new HtmlString(collect([
                $result->createdDestination ? 'Destinazione «'.$sheet->hotel->destination->name.'» creata (non attiva)'
                    .($sheet->hotel->destination->country ? ', paese '.$sheet->hotel->destination->country.'.' : ': paese non riconosciuto, completalo nella destinazione.') : null,
                $result->createdHotel ? 'Hotel «'.$sheet->hotel->name.'» creato (non attivo).' : 'Hotel «'.$sheet->hotel->name.'» già presente: listino aggiunto.',
                $sheet->rooms()->count().' camere, '.$result->bands.' fasce tariffarie.',
                $result->createdRoomTypes ? $result->createdRoomTypes.' tipologie create (inattive).' : null,
                count($anomalies) ? count($anomalies).' anomalie da controllare in «Quote».' : 'Nessuna anomalia.',
                'Controlla le quote e poi clicca «Pubblica».',
            ])->filter()->map(fn (string $line) => e($line))->implode('<br>')))
            ->persistent()
            ->send();
    }
}
