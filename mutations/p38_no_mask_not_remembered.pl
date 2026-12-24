# renormalise_values: settings without a mask are forgotten when the current mask does not take the value.
s~return \$readings;~return array_filter(\$readings, 'is_string');~s;
