DO $safety$
begin
 if current_database() not like 'campusspace_sql_%' or inet_server_addr() <> '127.0.0.1'::inet or inet_server_port() <> 55439 then
  raise exception 'Isolated SQL tests require a task-created campusspace_sql_* database on 127.0.0.1:55439';
 end if;
end;
$safety$;
-- Isolated-test fixture ONLY. Never run against a shared or production database.
-- Simulates the existing legacy private tables without inserting legacy accounts.
create table campus_private.users (
 id uuid primary key references public.profiles(id), email varchar(254) unique not null,
 password varchar(255) not null, email_verified_at timestamptz, remember_token varchar(100),
 created_at timestamptz, updated_at timestamptz
);
create table campus_private.notifications (
 id uuid primary key, type varchar(255) not null, notifiable_type varchar(255) not null,
 notifiable_id uuid not null references campus_private.users(id), data text not null,
 read_at timestamptz,created_at timestamptz,updated_at timestamptz
);
alter table campus_private.users enable row level security;
alter table campus_private.notifications enable row level security;
revoke all on campus_private.users,campus_private.notifications from public,anon,authenticated,service_role;
create table public.migrations(id integer primary key, migration text, batch integer);
revoke all on public.migrations from public,anon,authenticated;
