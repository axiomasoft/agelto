WITH observation AS (SELECT ?::timestamptz AS at),
stages(stage, purpose, lane, task) AS (VALUES
    ('listing', 'acquisition', 'acquisition.listing', 'listing_csv'),
    ('detail', 'acquisition', 'acquisition.detail', 'detail_part'),
    ('download', 'documents', 'download', 'document'),
    ('prepare', 'documents', 'prepare', NULL),
    ('screening', 'documents', 'analysis.screening', NULL),
    ('extraction', 'documents', 'analysis.extraction', NULL),
    ('publication', 'documents', 'publication', NULL)
),
paused AS (SELECT scope_key FROM prc_control_scopes WHERE desired_mode <> 'enabled'),
active AS (
    SELECT s.*, NOT EXISTS (SELECT FROM paused WHERE scope_key = purpose || ':platform:' || ?::text) source_active
    FROM stages s
    WHERE NOT EXISTS (SELECT FROM paused WHERE scope_key IN ('system', purpose, purpose || ':stage:' || stage))
      AND (
        (NOT EXISTS (SELECT FROM paused WHERE scope_key = purpose || ':platform:' || ?::text)
          AND (purpose <> 'documents' OR EXISTS (SELECT FROM prc_settings WHERE "group"='pipeline_concurrency'
              AND name='auto_analysis_enabled' AND payload::text='true')))
        OR EXISTS (SELECT FROM prc_process_work w WHERE w.stage=s.stage AND w.cohort_key<>'platform:' || ?::text
             AND w.state IN ('ready','admitted','running','deferred')
             AND NOT EXISTS (SELECT FROM paused WHERE scope_key=purpose || ':' ||
                 CASE WHEN w.cohort_key='manual' THEN 'cohort:manual' ELSE w.cohort_key END))
      )
),
-- The three aggregates use the same cohort mask, including manual work.
excluded AS (
    SELECT stage, CASE WHEN scope_key = purpose || ':cohort:manual' THEN 'manual'
                       ELSE substr(scope_key, length(purpose)+2) END AS cohort_key
    FROM active JOIN paused ON scope_key LIKE purpose || ':platform:%' OR scope_key = purpose || ':cohort:manual'
),
queue AS (
    SELECT w.stage,
        count(*) FILTER (WHERE state='ready') ready,
        extract(epoch FROM at-min(created_at) FILTER (WHERE state IN ('ready','admitted','running')
            OR (state='deferred' AND due_at<=at)))::int oldest_active_s,
        count(*) FILTER (WHERE state='admitted') admitted,
        count(*) FILTER (WHERE state='running') leased,
        count(*) FILTER (WHERE state='blocked') blocked,
        count(*) FILTER (WHERE state='deferred') deferred,
        count(*) FILTER (WHERE state='deferred' AND due_at<=at) due,
        count(*) FILTER (WHERE state='running' AND lease_until<at) expired,
        extract(epoch FROM at-min(updated_at) FILTER (WHERE state='ready'))::int ready_s,
        extract(epoch FROM at-min(updated_at) FILTER (WHERE state='admitted'))::int admitted_s,
        extract(epoch FROM at-min(updated_at) FILTER (WHERE state='running'))::int leased_s,
        extract(epoch FROM at-min(updated_at) FILTER (WHERE state='blocked'))::int blocked_s,
        extract(epoch FROM at-min(updated_at) FILTER (WHERE state='deferred'))::int deferred_s,
        extract(epoch FROM at-min(due_at) FILTER (WHERE state='deferred' AND due_at<=at))::int overdue_s
    FROM prc_process_work w JOIN active USING(stage) CROSS JOIN observation
    WHERE state IN ('ready','admitted','running','blocked','deferred')
      AND NOT EXISTS (SELECT FROM excluded e WHERE (e.stage,e.cohort_key)=(w.stage,w.cohort_key))
      AND NOT EXISTS (SELECT FROM prc_operation_intents i WHERE i.id=w.intent_id AND i.state='pending')
    GROUP BY w.stage,at
),
flow AS (
    SELECT w.stage,
        count(*) FILTER (WHERE new_state='succeeded' AND occurred_at>=at-interval '30 min') m30,
        count(*) FILTER (WHERE new_state='succeeded' AND occurred_at>=at-interval '1 hour') h1,
        count(*) FILTER (WHERE new_state='succeeded') h24,
        count(*) FILTER (WHERE new_state='blocked') blocked_m30,
        mode() WITHIN GROUP (ORDER BY t.reason_code) FILTER (WHERE new_state='blocked') blocked_reason
    FROM prc_process_transitions t JOIN prc_process_work w ON w.id=t.work_id
    JOIN active s ON s.stage=w.stage CROSS JOIN observation
    WHERE entity_kind='work' AND occurred_at<at
      AND ((new_state='succeeded' AND occurred_at>=at-interval '1 day')
           OR (new_state='blocked' AND occurred_at>=at-interval '30 min'))
      AND NOT EXISTS (SELECT FROM excluded e WHERE (e.stage,e.cohort_key)=(w.stage,w.cohort_key))
    GROUP BY w.stage
),
attempts AS (
    SELECT w.stage, count(*) attempts,
        count(*) FILTER (WHERE a.failure_class IS NOT NULL OR a.terminal_kind IN ('blocked','failed_item')) errors,
        count(*) FILTER (WHERE a.terminal_kind='interrupted' OR (a.terminal_kind='deferred' AND a.failure_class IS NOT NULL)) retries,
        count(*) FILTER (WHERE a.terminal_kind='deferred' AND a.failure_class IS NULL) waits,
        string_agg(DISTINCT a.handler_version, ',' ORDER BY a.handler_version)
            FILTER (WHERE a.started_at>=at-interval '5 min') versions
    FROM prc_process_attempts a JOIN prc_process_work w ON w.id=a.work_id
    JOIN active s ON s.stage=w.stage CROSS JOIN observation
    WHERE a.finished_at>=at-interval '30 min' AND a.finished_at<at
      AND NOT EXISTS (SELECT FROM excluded e WHERE (e.stage,e.cohort_key)=(w.stage,w.cohort_key))
    GROUP BY w.stage
),
browser AS (
    SELECT l.task_kind, count(*) FILTER (WHERE t.status='failed') bh_failed,
        count(*) FILTER (WHERE t.status IN ('failed','consumed')) bh_terminal
    FROM bh_tasks t JOIN prc_browsehub_task_links l ON l.task_id=t.id CROSS JOIN observation
    WHERE t.updated_at>=at-interval '5 min' AND t.updated_at<at
    GROUP BY l.task_kind
)
SELECT s.stage, s.source_active, l.max_running, l.max_outstanding, parent.max_running parent_running_limit,
       parent.max_outstanding parent_outstanding_limit,
       (SELECT count(*) FROM prc_process_reservations WHERE lane_id=parent.id AND state='running') parent_running,
       (SELECT count(*) FROM prc_process_reservations WHERE lane_id=parent.id) parent_outstanding,
       q.ready,q.oldest_active_s,q.admitted,q.leased,q.blocked,f.blocked_m30,f.blocked_reason,q.deferred,q.due,q.expired,
       q.ready_s,q.admitted_s,q.leased_s,q.blocked_s,q.deferred_s,q.overdue_s,
       f.m30,f.h1,f.h24,a.attempts,a.errors,a.retries,a.waits,a.versions,b.bh_failed,b.bh_terminal
FROM active s LEFT JOIN prc_process_lanes l ON l.lane_key=s.lane
LEFT JOIN prc_process_lanes parent ON parent.id=l.parent_lane_id
LEFT JOIN queue q USING(stage) LEFT JOIN flow f USING(stage) LEFT JOIN attempts a USING(stage)
LEFT JOIN browser b ON b.task_kind=s.task AND s.source_active
