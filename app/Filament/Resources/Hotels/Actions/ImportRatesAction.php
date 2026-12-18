<?php

namespace App\Filament\Resources\Hotels\Actions;

use App\Filament\Resources\Hotels\Pages\EditHotel;
use App\Models\Hotel;
use App\Services\RateSheets\RateSheetImporter;
use App\Services\RateSheets\RateSheetImportException;
use App\Services\RateSheets\RateSheetImportResult;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * «Importa quote»: un PDF, un clic, esito con conteggi e anomalie.
 * Nella scheda hotel importa in quell'hotel; nell'elenco hotel trova o
 * crea (non attivi) hotel e destinazione del listino.
 */
class ImportRatesAction
{
    public static function make(bool $inHotel): Action
    {
        return Action::make('importRates')
            ->label('Importa quote')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->visible(fn (): bool => (bool) auth()->user()?->isAdmin())
            ->modalHeading('Importa quote da listino PDF')
            ->modalDescription($inHotel
                ? 'Il listino viene salvato nella scheda hotel. Allotment, pacchetti e prezzi di vendita non cambiano.'
                : 'Se hotel o destinazione del listino non esistono vengono creati non attivi. Allotment, pacchetti e prezzi di vendita non cambiano.')
            ->modalSubmitActionLabel('Importa')
            ->schema([
                FileUpload::make('file')
                    ->label('Listino PDF')
                    ->acceptedFileTypes(['application/pdf'])
                    ->maxSize(10240)
                    ->storeFiles(false)
                    ->required(),
            ])
            ->action(function (array $data, ?Hotel $record, RateSheetImporter $importer, Component $livewire) use ($inHotel): void {
                /** @var TemporaryUploadedFile $file */
                $file = Arr::first(Arr::wrap($data['file']));

                try {
                    $result = $inHotel
                        ? $importer->import($record, $file->getRealPath(), $file->getClientOriginalName(), auth()->user())
                        : $importer->importCreatingHotel($file->getRealPath(), $file->getClientOriginalName(), auth()->user());
                } catch (RateSheetImportException $e) {
                    Notification::make()->danger()->title('Import non eseguito')->body($e->getMessage())->persistent()->send();

                    return;
                } finally {
                    $file->delete();
                }

                static::notify($result);

                $livewire->redirect(EditHotel::getUrl(['record' => $result->sheet->hotel_id]));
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
                $result->createdHotel ? 'Hotel creato (non attivo).' : null,
                $sheet->rooms()->count().' camere, '.$result->bands.' fasce tariffarie.',
                $result->createdRoomTypes.' tipologie create (inattive).',
                count($anomalies).' anomalie'.($anomalies ? ':' : '.'),
                ...$anomalies,
            ])->filter()->map(fn (string $line) => e($line))->implode('<br>')))
            ->persistent()
            ->send();
    }
}
