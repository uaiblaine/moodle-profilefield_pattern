# renormalise_values::queue(): a change made while a task runs finds that task and queues nothing.
s~queue_adhoc_task\(\$task\);~queue_adhoc_task(\$task, true);~s;
