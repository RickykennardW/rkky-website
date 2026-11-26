<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (config('campusspace.realtime.enabled')) {
            $url = config('campusspace.realtime.url');
            $key = config('campusspace.realtime.publishable_key');

            if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)
                || parse_url($url, PHP_URL_SCHEME) !== 'https'
                || ! is_string($key) || $key === '') {
                throw new RuntimeException('Set a valid SUPABASE_URL and SUPABASE_PUBLISHABLE_KEY when enabling Supabase Realtime.');
            }
        }

        DB::unprepared(<<<'SQL'
            create table public.campusspace_status_signal (
                singleton boolean primary key default true check (singleton),
                changed_at timestamptz not null default now()
            );
            insert into public.campusspace_status_signal (singleton) values (true);

            alter table public.campusspace_status_signal enable row level security;
            revoke all on public.campusspace_status_signal from public, anon, authenticated, service_role;
            grant select on public.campusspace_status_signal to anon, authenticated;
            create policy read_campusspace_status_signal on public.campusspace_status_signal
                for select to anon, authenticated using (true);

            create function campus_private.signal_campus_status_change() returns trigger
            language plpgsql security definer set search_path = '' as $$
            begin
                insert into public.campusspace_status_signal (singleton, changed_at)
                values (true, clock_timestamp())
                on conflict (singleton) do update set changed_at = excluded.changed_at;

                if tg_op = 'DELETE' then
                    return old;
                end if;
                return new;
            end;
            $$;
            revoke all on function campus_private.signal_campus_status_change() from public, anon, authenticated, service_role;

            create trigger campusspace_signal_room_changes
                after insert or update or delete on public.rooms
                for each row execute function campus_private.signal_campus_status_change();
            create trigger campusspace_signal_booking_changes
                after insert or update or delete on public.bookings
                for each row execute function campus_private.signal_campus_status_change();
            SQL);

        $publicationExists = (int) DB::scalar("select count(*) from pg_catalog.pg_publication where pubname = 'supabase_realtime'") > 0;

        if ($publicationExists) {
            $tablePublished = (int) DB::scalar(<<<'SQL'
                select count(*) from pg_catalog.pg_publication_tables
                where pubname = 'supabase_realtime'
                    and schemaname = 'public'
                    and tablename = 'campusspace_status_signal'
                SQL);

            if (! $tablePublished) {
                DB::statement('alter publication supabase_realtime add table public.campusspace_status_signal');
            }
        } elseif (config('campusspace.realtime.enabled')) {
            throw new RuntimeException('Enable Supabase Realtime before migrating CampusSpace with SUPABASE_REALTIME_ENABLED=true.');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Removing the CampusSpace Realtime signal could interrupt live room monitoring.');
    }
};
