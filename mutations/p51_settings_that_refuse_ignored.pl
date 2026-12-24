# renormalise_values::new_shape(): settings whose reading the current ones refuse have no say.
s~return in_array\(null, \$shapes, true\) \? null : self::agreed\(\$shapes\);~return self::agreed(\$shapes);~s;
