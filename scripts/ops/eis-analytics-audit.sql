-- psql -X -v ON_ERROR_STOP=1 -f scripts/ops/eis-analytics-audit.sql
-- -v candidates=on additionally emits each candidate with a reproducible source.
\set ON_ERROR_STOP on
BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL statement_timeout = '90s';

SELECT now() AS observed_at, current_database() AS database;
SELECT r.code, count(p.id) AS discovered, count(p.succeeded_at) AS succeeded,
       count(e.procurement_id) AS detail, count(p.customer_org_id) AS scalar_customer,
       count(p.initial_price) AS price, count(p.region_code) AS region, count(p.okved_code) AS okved,
       count(e.ikz) AS ikz, count(e.ikz_customer_code) AS ikz_customer, count(e.etp_name) AS etp
FROM prc_registries r JOIN prc_platforms pf ON pf.id = r.platform_id AND pf.code = 'eis'
LEFT JOIN prc_procurements p ON p.registry_id = r.id
LEFT JOIN prc_eis_details e ON e.procurement_id = p.id GROUP BY r.code;

SELECT format('SELECT %L AS dictionary, count(*) AS rows, count(distinct code) AS codes, count(*) filter(where btrim(name) = '''') AS blank_names FROM public.%I', tablename, tablename)
FROM pg_tables WHERE schemaname = 'public' AND tablename IN
('ref_okpd2','ref_okved2','ref_ktru','ref_kbk','ref_okei','ref_oktmo','ref_etp','ref_eis_doc_kinds',
 'ref_eis_requirements','ref_pp615_work_types','ref_budget_levels','ref_okopf') ORDER BY 1
\gexec

SELECT count(*) AS organizations, count(inn) AS inn, count(kpp) AS kpp, count(ogrn) AS ogrn, count(region_code) AS region
FROM org_organizations;
SELECT role, count(*) AS links, count(distinct p.procurement_id) AS procurements,
       count(distinct p.organization_id) AS organizations, count(o.inn) AS inn,
       count(o.kpp) AS kpp, count(o.ogrn) AS ogrn
FROM prc_procurement_parties p JOIN prc_eis_details e USING (procurement_id)
LEFT JOIN org_organizations o ON o.id = p.organization_id GROUP BY role;

WITH customers AS (
 SELECT e.procurement_id, count(pp.id) AS n, min(pp.organization_id) AS sole
 FROM prc_eis_details e LEFT JOIN prc_procurement_parties pp
 ON pp.procurement_id = e.procurement_id AND pp.role = 'customer' GROUP BY 1
)
SELECT count(*) FILTER (WHERE n = 0) AS no_customer, count(*) FILTER (WHERE n > 1) AS joint,
       count(*) FILTER (WHERE customer_org_id IS DISTINCT FROM CASE WHEN n = 1 THEN sole END) AS wrong_scalar
FROM customers c JOIN prc_procurements p ON p.id = c.procurement_id;

SELECT count(*) AS lots, count(distinct procurement_id) AS procurements, count(lot_guid) AS guid
FROM prc_lots JOIN prc_eis_details USING (procurement_id);

SELECT classifier_scheme, count(*) AS items, count(distinct i.procurement_id) AS procurements,
       count(i.lot_id) AS linked, count(i.classifier_code) AS code, count(i.okpd2_ref_id) AS okpd2,
       count(i.ktru_ref_id) AS ktru, count(i.quantity) AS quantity, count(i.unit) AS unit,
       count(i.unit_price) AS unit_price, count(i.total_cost) AS total_cost,
       count(*) FILTER (WHERE i.lot_id IS NOT NULL AND i.procurement_id IS DISTINCT FROM l.procurement_id) AS wrong_lot
FROM prc_items i JOIN prc_eis_details e USING (procurement_id)
LEFT JOIN prc_lots l ON l.id = i.lot_id GROUP BY classifier_scheme;

SELECT kind, count(*) AS rows, count(distinct procurement_id) AS procurements, count(kbk) AS kbk,
       count(kbk_ref_id) AS resolved, count(kvr) AS kvr, count(fiscal_year) AS year, count(amount) AS amount
FROM prc_financing JOIN prc_eis_details USING (procurement_id) GROUP BY kind;
SELECT status, count(*) AS bids, count(distinct procurement_id) AS procurements, count(organization_id) AS identified, count(price) AS priced
FROM prc_bids JOIN prc_eis_details USING (procurement_id) GROUP BY status;
SELECT status, count(*) AS awards, count(distinct procurement_id) AS procurements, count(winner_org_id) AS identified,
       count(final_price) AS priced, count(contract_registry_number) AS contract
FROM prc_awards JOIN prc_eis_details USING (procurement_id) GROUP BY status;

-- A match is a candidate for human review, never a published fact.
WITH sources AS (
 SELECT p.id AS procurement_id, p.current_revision_id, p.id AS row_id, 'prc_procurements.title' AS field, p.title AS body
 FROM prc_procurements p JOIN prc_eis_details e ON e.procurement_id = p.id
 UNION ALL
 SELECT p.id, p.current_revision_id, i.id, 'prc_items.name', i.name
 FROM prc_items i JOIN prc_eis_details e USING (procurement_id) JOIN prc_procurements p ON p.id = i.procurement_id
), rules(axis, term, pattern) AS (VALUES
 ('industry_category','school','\mшкол(а|ы|е|у|ой|ам|ах)?\M'),
 ('industry_category','road','\mавтомобильн[а-яё]+ дорог[а-яё]*\M'),
 ('work_type','capital_repair','\mкапитальн[а-яё]+ ремонт[а-яё]*\M'),
 ('material','asphalt_concrete','\mасфальтобетон[а-яё]*\M'),
 ('equipment','ventilation_system','\mсистем[а-яё]* вентиляции\M')
), matches AS (
 SELECT s.procurement_id, s.current_revision_id, s.row_id, s.field, r.axis, r.term,
        'eis-title/1' AS rule_version, encode(sha256(convert_to(s.body,'UTF8')), 'hex') AS input_sha256,
        regexp_instr(s.body, r.pattern, 1, 1, 0, 'i') AS start_char,
        regexp_instr(s.body, r.pattern, 1, 1, 1, 'i') AS end_char_exclusive
 FROM sources s CROSS JOIN rules r WHERE s.body ~* r.pattern
)
\if :{?candidates}
SELECT * FROM matches ORDER BY procurement_id, field, row_id, axis, term;
\else
SELECT axis, term, count(*) AS fields, count(distinct procurement_id) AS procurements FROM matches GROUP BY 1,2 ORDER BY 1,2;
\endif
COMMIT;
