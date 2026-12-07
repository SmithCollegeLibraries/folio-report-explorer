UPDATE report_templates
SET sql_template = REPLACE(sql_template, 'inventory."loc-campus__t"', 'inventory.loccampus__t'),
    updated_at = updated_at
WHERE slug = 'item-count-by-material-and-campus'
  AND LOCATE('inventory."loc-campus__t"', sql_template) > 0;

UPDATE report_templates
SET parameters = JSON_SET(
        parameters,
        REPLACE(JSON_UNQUOTE(JSON_SEARCH(parameters, 'one', 'campusName', NULL, '$[*].name')), '.name', '.options_sql'),
        REPLACE(
            JSON_UNQUOTE(JSON_EXTRACT(
                parameters,
                REPLACE(JSON_UNQUOTE(JSON_SEARCH(parameters, 'one', 'campusName', NULL, '$[*].name')), '.name', '.options_sql')
            )),
            'inventory."loc-campus__t"',
            'inventory.loccampus__t'
        )
    ),
    updated_at = updated_at
WHERE slug = 'item-count-by-material-and-campus'
  AND JSON_SEARCH(parameters, 'one', 'campusName', NULL, '$[*].name') IS NOT NULL
  AND LOCATE(
      'inventory."loc-campus__t"',
      JSON_UNQUOTE(JSON_EXTRACT(
          parameters,
          REPLACE(JSON_UNQUOTE(JSON_SEARCH(parameters, 'one', 'campusName', NULL, '$[*].name')), '.name', '.options_sql')
      ))
  ) > 0;
