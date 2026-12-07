UPDATE report_templates
SET sql_template = REPLACE(sql_template, 'inventory."loc-campus__t"', 'inventory.loccampus__t'),
    updated_at = updated_at
WHERE slug = 'item-count-by-material-and-campus'
  AND LOCATE('inventory."loc-campus__t"', sql_template) > 0;

UPDATE report_templates
SET parameters = JSON_SET(
        parameters,
        REPLACE(JSON_UNQUOTE(JSON_SEARCH(parameters, 'one', _utf8mb4'campusName' COLLATE utf8mb4_general_ci, NULL, '$[*].name')), '.name', '.options_sql'),
        REPLACE(
            JSON_UNQUOTE(JSON_EXTRACT(
                parameters,
                REPLACE(JSON_UNQUOTE(JSON_SEARCH(parameters, 'one', _utf8mb4'campusName' COLLATE utf8mb4_general_ci, NULL, '$[*].name')), '.name', '.options_sql')
            )),
            'inventory."loc-campus__t"',
            'inventory.loccampus__t'
        )
    ),
    updated_at = updated_at
WHERE slug = 'item-count-by-material-and-campus'
  AND JSON_LENGTH(JSON_SEARCH(parameters, 'all', _utf8mb4'campusName' COLLATE utf8mb4_general_ci, NULL, '$[*].name')) = 1
  AND BINARY JSON_UNQUOTE(JSON_EXTRACT(
      parameters,
      JSON_UNQUOTE(JSON_SEARCH(parameters, 'one', _utf8mb4'campusName' COLLATE utf8mb4_general_ci, NULL, '$[*].name'))
  )) = BINARY 'campusName'
  AND LOCATE(
      'inventory."loc-campus__t"',
      JSON_UNQUOTE(JSON_EXTRACT(
          parameters,
          REPLACE(JSON_UNQUOTE(JSON_SEARCH(parameters, 'one', _utf8mb4'campusName' COLLATE utf8mb4_general_ci, NULL, '$[*].name')), '.name', '.options_sql')
      ))
  ) > 0
  AND BINARY JSON_EXTRACT(
      parameters,
      REPLACE(JSON_UNQUOTE(JSON_SEARCH(parameters, 'one', _utf8mb4'campusName' COLLATE utf8mb4_general_ci, NULL, '$[*].name')), '.name', '.options_sql')
  ) = BINARY JSON_QUOTE(JSON_UNQUOTE(JSON_EXTRACT(
      parameters,
      REPLACE(JSON_UNQUOTE(JSON_SEARCH(parameters, 'one', _utf8mb4'campusName' COLLATE utf8mb4_general_ci, NULL, '$[*].name')), '.name', '.options_sql')
  )));
