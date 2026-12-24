# renormalise_values: the task queued again no longer knows the settings before the change.
s~self::queue\(\$fieldid, \$previous, time~self::queue(\$fieldid, [], time~s;
