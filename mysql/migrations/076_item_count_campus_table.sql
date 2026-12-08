UPDATE report_templates
SET sql_template = REPLACE(sql_template, 'inventory."loc-campus__t"', 'inventory.loccampus__t'),
    updated_at = updated_at
WHERE slug = 'item-count-by-material-and-campus'
  AND LOCATE(BINARY 'inventory."loc-campus__t"', BINARY sql_template) > 0;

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
  AND JSON_LENGTH(JSON_SEARCH(LOWER(parameters), 'all', 'campusname', NULL, '$[*].name')) = 1
  AND JSON_SEARCH(parameters, 'one', 'campusName', NULL, '$[*].name') IS NOT NULL
  AND JSON_UNQUOTE(JSON_SEARCH(parameters, 'one', 'campusName', NULL, '$[*].name')) = CONCAT(
      SUBSTRING_INDEX(JSON_UNQUOTE(JSON_SEARCH(parameters, 'one', 'campusName', NULL, '$[*].name')), ']', 1),
      '].name'
  )
  AND BINARY JSON_UNQUOTE(JSON_EXTRACT(
      parameters,
      JSON_UNQUOTE(JSON_SEARCH(parameters, 'one', 'campusName', NULL, '$[*].name'))
  )) = BINARY 'campusName'
  AND LOCATE(
      BINARY 'inventory."loc-campus__t"',
      BINARY JSON_UNQUOTE(JSON_EXTRACT(
          parameters,
          REPLACE(JSON_UNQUOTE(JSON_SEARCH(parameters, 'one', 'campusName', NULL, '$[*].name')), '.name', '.options_sql')
      ))
  ) > 0
  AND BINARY JSON_EXTRACT(
      parameters,
      REPLACE(JSON_UNQUOTE(JSON_SEARCH(parameters, 'one', 'campusName', NULL, '$[*].name')), '.name', '.options_sql')
  ) = BINARY JSON_QUOTE(JSON_UNQUOTE(JSON_EXTRACT(
      parameters,
      REPLACE(JSON_UNQUOTE(JSON_SEARCH(parameters, 'one', 'campusName', NULL, '$[*].name')), '.name', '.options_sql')
  )));
