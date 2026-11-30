<?php

namespace App\Services\Supabase;

use App\Models\Booking;
use App\Models\BookingEquipment;
use App\Models\Equipment;
use App\Models\EquipmentLoan;
use App\Models\Profile;
use App\Models\Room;
use App\Models\RoomFacility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/** Read-only PostgREST queries. All writes go through atomic RPCs. */
final class ReadQuery
{
    private array $filters = [];

    private array $order = [];

    private ?string $projection = null;

    public static function dashboardBookings(): self
    {
        $query = new self(Booking::class);
        $query->projection = 'id,status,starts_at,ends_at,room:rooms(name)';

        return $query;
    }

    private ?int $maximum = null;

    public function __construct(private string $model) {}

    public function with($relations): self
    {
        return $this;
    } // Relations are embedded by the fixed select below.

    public function ownedBy($user): self
    {
        return $this->where('user_id', $user->id);
    }

    public function where(string $column, mixed $operator, mixed $value = null): self
    {
        if (func_num_args() === 2) {
            $value = $operator;
            $operator = '=';
        }
        $op = ['=' => 'eq', '!=' => 'neq', '>' => 'gt', '>=' => 'gte', '<' => 'lt', '<=' => 'lte'][$operator] ?? throw new \InvalidArgumentException('Unsupported filter');
        if ($value instanceof \DateTimeInterface) {
            $value = $value->format(DATE_ATOM);
        }
        $this->filters[] = [$column, $op.'.'.(is_bool($value) ? ($value ? 'true' : 'false') : $value)];

        return $this;
    }

    public function whereNull(string $column): self
    {
        $this->filters[] = [$column, 'is.null'];

        return $this;
    }

    public function whereNotNull(string $column): self
    {
        $this->filters[] = [$column, 'not.is.null'];

        return $this;
    }

    public function whereIn(string $column, array $values): self
    {
        $this->filters[] = [$column, 'in.('.implode(',', array_map(fn ($v) => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $v).'"', $values)).')'];

        return $this;
    }

    public function whereHas(string $relation, callable $callback): self
    {
        [$model, $foreign, $local] = match ($relation) {
            'facilities' => [RoomFacility::class, 'room_id', 'id'],
            'booking' => [Booking::class, 'id', 'booking_id'],
            default => throw new \InvalidArgumentException('Unsupported relationship filter'),
        };
        $query = new self($model);
        $callback($query);

        return $this->whereIn($local, $query->get()->pluck($foreign)->all());
    }

    public function orderBy(string $column, string $direction = 'asc'): self
    {
        $this->order[] = $column.'.'.($direction === 'desc' ? 'desc' : 'asc');

        return $this;
    }

    public function orderByDesc(string $column): self
    {
        return $this->orderBy($column, 'desc');
    }

    public function latest(): self
    {
        return $this->orderByDesc('created_at');
    }

    public function limit(int $limit): self
    {
        $this->maximum = $limit;

        return $this;
    }

    public function find($id): ?Model
    {
        return $id === null ? null : $this->where('id', $id)->limit(1)->get()->first();
    }

    public function findOrFail($id): Model
    {
        return $this->find($id) ?? abort(404);
    }

    public function count(): int
    {
        return $this->fetch(1, 0, true)['total'];
    }

    public function get(array $columns = ['*']): Collection
    {
        $rows = [];
        $offset = 0;
        do {
            $size = min(500, ($this->maximum ?? PHP_INT_MAX) - $offset);
            if ($size <= 0) {
                break;
            }
            $page = $this->fetch($size, $offset);
            abort_unless(is_array($page) && array_is_list($page), 503);
            array_push($rows, ...$page);
            $offset += count($page);
            // Continue until empty, including when server max_rows is smaller than requested.
        } while ($page !== [] && $offset < ($this->maximum ?? PHP_INT_MAX));

        return collect($rows)->map(fn ($row) => self::hydrate($this->model, $row));
    }

    private function fetch(int $size, int $offset, bool $count = false): array
    {
        $client = app(Client::class);
        $table = (new $this->model)->getTable();
        $select = $this->projection ?? match ($this->model) {
            Room::class => '*,facilities:room_facilities(*)',
            Booking::class => '*,room:rooms(*),profile:profiles!bookings_user_id_fkey(*),items:booking_equipment(*,equipment(*)),loans:equipment_loans(*,item:booking_equipment(equipment(*)))',
            EquipmentLoan::class => '*,item:booking_equipment(equipment(*),booking:bookings(*,profile:profiles!bookings_user_id_fkey(*)))',
            default => '*',
        };
        $params = ['select' => $select, 'order' => implode(',', array_values(array_unique([...$this->order, ...$this->defaultOrder()]))), 'limit' => $size, 'offset' => $offset];
        if ($this->filters !== []) {
            $params['and'] = '('.implode(',', array_map(fn ($f) => $f[0].'.'.$f[1], $this->filters)).')';
        }

        return $client->request('GET', 'rest/v1/'.$table, $params, $client->token(), $count);
    }

    private function defaultOrder(): array
    {
        return match ($this->model) {
            RoomFacility::class => ['room_id.asc', 'facility.asc'],
            EquipmentLoan::class, BookingEquipment::class => ['booking_id.asc', 'equipment_id.asc'],
            default => ['id.asc'],
        };
    }

    public function paginate(int $size): LengthAwarePaginator
    {
        $page = LengthAwarePaginator::resolveCurrentPage();
        $result = $this->fetch($size, ($page - 1) * $size, true);
        $items = collect($result['rows'])->map(fn ($row) => self::hydrate($this->model, $row));

        return new LengthAwarePaginator($items, $result['total'], $size, $page, ['path' => request()->url()]);
    }

    public static function hydrate(string $class, array $row): Model
    {
        if ($class === EquipmentLoan::class && array_key_exists('item', $row)) {
            $row['equipment'] = $row['item']['equipment'] ?? null;
            $row['booking'] = $row['item']['booking'] ?? null;
            unset($row['item']);
        }
        $relations = match ($class) {
            Room::class => ['facilities' => [RoomFacility::class, true]],
            Booking::class => ['room' => [Room::class, false], 'profile' => [Profile::class, false], 'items' => [BookingEquipment::class, true], 'loans' => [EquipmentLoan::class, true]],
            EquipmentLoan::class => ['equipment' => [Equipment::class, false], 'booking' => [Booking::class, false]],
            BookingEquipment::class => ['equipment' => [Equipment::class, false]],
            default => [],
        };
        $attributes = array_diff_key($row, $relations);
        // Eloquent casts expect serialized JSON attributes. Models are used only as view DTOs.
        foreach ($attributes as $key => $value) {
            if (is_array($value)) {
                $attributes[$key] = json_encode($value, JSON_THROW_ON_ERROR);
            }
        }
        $model = (new $class)->newFromBuilder($attributes);
        foreach ($relations as $name => [$target, $many]) {
            $value = $row[$name] ?? null;
            $model->setRelation($name, $many
                ? (new $target)->newCollection(array_map(fn ($r) => self::hydrate($target, $r), $value ?? []))
                : ($value === null ? null : self::hydrate($target, $value)));
        }

        return $model;
    }
}
