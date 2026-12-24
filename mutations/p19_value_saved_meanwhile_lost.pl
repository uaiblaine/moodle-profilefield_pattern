# renormalise_values: the write ignores what another request saved meanwhile.
s~'id = :id AND ' \. \$DB->sql_equal\('data', ':stored'\)~'id = :id AND (1 = 1 OR ' . \$DB->sql_equal('data', ':stored') . ')'~s;
