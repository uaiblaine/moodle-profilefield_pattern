# define_save(): a change of pattern settings never queues the rewrite.
s~if \(config::from_field\(\$before\) !== config::from_field\(\$after\)\) \{~if (false) {~s;
