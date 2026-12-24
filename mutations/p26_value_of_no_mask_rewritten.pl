# renormalise_values: a raw value is rewritten when the mask is removed.
s~!api::masks\(\$config\) \|\| \(\$accepted && ~(\$accepted \&\& api::masks(\$config) \&\& ~s;
