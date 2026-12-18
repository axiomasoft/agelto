<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Discovery;

use App\Models\Procurement\Discovery\Analysis;
use App\Models\Procurement\Discovery\Term;
use App\Services\Procurement\Discovery\Operator\Access;
use App\Services\Procurement\Discovery\Operator\Decision;
use App\Services\Procurement\Discovery\Operator\ManualQueue;
use App\Support\Database\SqlRow;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

final class DiscoveryActions
{
    public static function evidence(): Action
    {
        return Action::make('evidence')->label('Цитаты и граф')->modalSubmitAction(false)->modalCancelActionLabel('Закрыть')
            ->authorize(fn () => Access::allows('view'))
            ->modalContent(function (Model $record): HtmlString {
                $id = $record instanceof Term ? $record->getAttribute('example') : $record->getKey();
                $analysis = Access::analyses()->whereKey($id)->firstOrFail();
                /** @var array{terms:list<array{label:string,reason:string,evidence:array{quote:string,fragment:string}}>,nodes:list<mixed>,edges:list<mixed>,excluded_code:?string,evidence?:array{quote:string,fragment:string}} $data */
                $data = $analysis->getAttribute('clean_result');
                $row = SqlRow::from((object) $analysis->getAttributes());
                $lines = ['Версия №'.$row->int('document_version_id').' · '.$row->string('filename')];
                foreach ($data['terms'] as $term) {
                    $lines[] = $term['label'].' · '.$term['reason']."\n".$term['evidence']['fragment'].' — «'.$term['evidence']['quote'].'»';
                }
                if (isset($data['evidence'])) {
                    $lines[] = 'Исключение '.$data['excluded_code'].' · '.$data['evidence']['fragment'].' — «'.$data['evidence']['quote'].'»';
                }
                $lines[] = json_encode(['nodes' => $data['nodes'], 'edges' => $data['edges']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

                return new HtmlString('<pre style="white-space:pre-wrap;overflow-wrap:anywhere">'.e(implode("\n\n", $lines)).'</pre>');
            });
    }

    public static function requests(): Action
    {
        return Action::make('requests')->label('Мои заявки')->modalSubmitAction(false)->modalCancelActionLabel('Закрыть')
            ->authorize(fn () => Access::allows('submit'))
            ->modalContent(function (): HtmlString {
                $actor = Access::actor('submit');
                $jobs = DB::table('discovery.runs as r')->join('discovery.jobs as j', 'j.run_id', 'r.id')
                    ->joinSub(Access::versions(), 'source', 'source.id', 'j.document_version_id')
                    ->where('r.actor_id', $actor)->where('r.mode', 'manual')
                    ->whereRaw("source.hash=j.content_hash AND source.size_bytes=j.size_bytes AND source.purchases @> (j.scope->'procurements')")
                    ->orderByDesc('r.created_at')->limit(20)->get(['j.document_version_id', 'j.state', 'source.filename']);
                $lines = [];
                foreach ($jobs as $job) {
                    $row = SqlRow::from($job);
                    $version = $row->int('document_version_id');
                    $state = match ($row->string('state')) {
                        'queued' => 'Ожидает в очереди', 'succeeded' => 'Готово', 'partial' => 'Частичный результат',
                        'failed' => 'Ошибка', 'skipped' => 'Пропущено', 'awaiting_receipt' => 'Ожидает ответа',
                        default => 'В работе',
                    };
                    $label = e('№'.$version.' · '.$row->string('filename').' — '.$state);
                    if (in_array($row->string('state'), ['succeeded', 'partial'], true)) {
                        $url = DocumentDiscoveryResource::getUrl('index', ['search' => $version]);
                        $label = '<a href="'.e($url).'">'.$label.'</a>';
                    }
                    $lines[] = $label;
                }

                return new HtmlString($lines === [] ? 'Нет заявок' : implode('<br>', $lines));
            });
    }

    public static function submit(): Action
    {
        return Action::make('submitDiscovery')->label('Отправить на discovery-анализ')
            ->authorize(fn () => Access::allows('submit'))
            ->schema([
                Hidden::make('command')->default(fn () => (string) Str::uuid())->required()->uuid(),
                Select::make('version')->label('Версия файла')->searchable()->required()
                    ->searchPrompt('Введите номер версии или документа')
                    ->getSearchResultsUsing(fn (string $search) => self::versions($search))
                    ->getOptionLabelUsing(fn (string $value) => self::versions(explode(':', $value)[0])[$value] ?? null),
                self::reason(),
                Checkbox::make('cost')->label('Подтверждаю расход до одного вызова AgentHub')->accepted(),
            ])->action(function (array $data): void {
                Access::actor('submit');
                if (! is_string($data['version']) || ! is_string($data['reason']) || ! is_string($data['command']) || ! preg_match('/^([1-9][0-9]*):([a-f0-9]{64})$/D', $data['version'], $match) || ! $data['cost']) {
                    abort(422);
                }
                try {
                    $id = app(ManualQueue::class)->enqueue($data['command'], (int) $match[1], $match[2], $data['reason']);
                    $queued = DB::table('discovery.jobs')->where('run_id', $id)->where('state', 'queued')->exists();
                    Notification::make()->title($queued ? 'Заявка добавлена в очередь' : 'Заявка уже существует')
                        ->body('Версия №'.$match[1].'. Запуск '.$id)->success()->send();
                } catch (DomainException $error) {
                    self::failure($error);
                }
            });
    }

    /** @return array<string,string> */
    private static function versions(string $search): array
    {
        Access::actor('submit');
        if (! ctype_digit($search)) {
            return [];
        }
        $rows = Access::versions()->where(fn (Builder $q) => $q->where('v.id', (int) $search)->orWhere('v.document_id', (int) $search))
            ->orderByRaw('v.id=? desc', [(int) $search])->orderByDesc('v.id')->limit(30)->get();
        $labels = [];
        foreach ($rows as $item) {
            $row = SqlRow::from($item);
            $id = $row->int('id');
            $labels[$id.':'.$row->string('hash')] = '#'.$id.' · '.$row->string('filename').' · '.($row->nullableInt('current_version_id') === $id ? 'текущая' : 'архивная');
        }

        return $labels;
    }

    public static function review(string $action): Action
    {
        return self::decision($action, $action === 'verified' ? 'Подтвердить исключение' : 'Оспорить исключение')
            ->visible(fn (Analysis $record) => $record->getAttribute('outcome') === 'excluded' && $record->getAttribute('superseded_at') === null);
    }

    public static function decide(string $action): Action
    {
        return self::decision($action, match ($action) {
            'confirm' => 'Подтвердить тип','ignored_forever' => 'Игнорировать навсегда','propose' => 'Предложить в конвейер',
            default => throw new DomainException('invalid_action'),
        })->modalDescription(fn (Term $record) => 'Решение по типу «'.SqlRow::from((object) $record->getAttributes())->string('label').'» действует для всего справочника Discovery. Маршруты конвейера не меняются.')
            ->visible(fn (Term $record) => $record->getAttribute('status') !== 'ignored_forever' &&
                ($action === 'ignored_forever' || ($record->getAttribute('status') === 'candidate' &&
                ($record->getAttribute('confirmed') === 'true') === ($action === 'propose'))));
    }

    private static function decision(string $action, string $label): Action
    {
        return Action::make($action)->label($label)->authorize(fn () => Access::allows('decide'))
            ->requiresConfirmation()->modalSubmitActionLabel('Подтвердить')
            ->schema([
                Hidden::make('command')->default(fn () => (string) Str::uuid())->required()->uuid(),
                Hidden::make('revision')->default(fn (Model $record) => $record->getAttribute($record instanceof Term ? 'revision' : 'review_revision'))->required(),
                Hidden::make('analysis')->default(fn (Model $record) => $record instanceof Term ? $record->getAttribute('example') : $record->getKey())->required()->uuid(),
                Select::make('analyzer')->label('Анализатор и правило отбора')->options(['tech_spec' => 'Техническое задание', 'estimate' => 'Смета'])
                    ->visible($action === 'propose')->required($action === 'propose'),
                self::reason(),
            ])->action(function (Model $record, array $data) use ($action): void {
                $key = $record->getKey();
                if (! is_string($key) || ! is_string($data['command']) || ! is_string($data['reason']) ||
                    ! is_string($data['analysis']) || ! is_numeric($data['revision']) ||
                    (isset($data['analyzer']) && ! is_string($data['analyzer'])) ||
                    ($record instanceof Analysis && $key !== $data['analysis'])) {
                    abort(403);
                }
                try {
                    (new Decision($data['command'], $data['analysis'], $record instanceof Term ? $key : null,
                        (int) $data['revision'], $action, $data['reason'], $data['analyzer'] ?? null))->apply();
                    Notification::make()->title('Решение сохранено')->success()->send();
                } catch (DomainException $error) {
                    self::failure($error);
                }
            });
    }

    private static function reason(): Textarea
    {
        return Textarea::make('reason')->label('Обоснование')->required()->maxLength(500);
    }

    private static function failure(DomainException $error): void
    {
        Notification::make()->title(match ($error->getMessage()) {
            'busy' => 'Анализ уже в очереди',
            'analyzer_required' => 'Требуется анализатор',
            'source_unavailable' => 'Нет доступного текста для анализа',
            'excluded' => 'Исключение подтверждено оператором',
            'discovery_paused' => 'Анализ документов приостановлен',
            'storage_quota_exceeded' => 'Исчерпана квота хранения Discovery',
            'agenthub_target_required' => 'Не выбрана цель AgentHub',
            default => 'Данные изменились. Обновите список и проверьте выбор.',
        })->warning()->send();
    }
}
