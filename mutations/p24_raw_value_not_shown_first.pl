# renormalise_values::characters(): a raw value is not read as its own settings show it.
s~(\$mask = array_intersect_key.*?\$shown = )api::format\(\$config, \$stored\);~$1\$stored;~s;
