# define_save(): every save of an existing field queues the rewrite.
s~if \(config::from_field\(\$before\) !== config::from_field\(\$after\)\) \{~if (true) {~s;
