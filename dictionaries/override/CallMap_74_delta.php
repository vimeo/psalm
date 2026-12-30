<?php // phpcs:ignoreFile

return [
  'added' => [
    'mb_str_split' => [
      0 => 'false|list<string>',
      'str' => 'string',
      'split_length=' => 'int<1, max>',
      'encoding=' => 'string',
    ],
    'openssl_x509_verify' => [
      0 => 'int',
      'cert' => 'resource|string',
      'key' => 'array<array-key, mixed>|resource|string',
    ],
    'password_algos' => [
      0 => 'list<string>',
    ],
    'reflectionproperty::gettype' => [
      0 => 'ReflectionType|null',
    ],
    'reflectionproperty::hastype' => [
      0 => 'bool',
    ],
    'reflectionproperty::isinitialized' => [
      0 => 'bool',
      'object=' => 'object',
    ],
    'sapi_windows_generate_ctrl_event' => [
      0 => 'bool',
      'event' => 'int',
      'pid=' => 'int',
    ],
    'sapi_windows_set_ctrl_handler' => [
      0 => 'bool',
      'handler' => 'callable[impure]|null',
      'add=' => 'bool',
    ],
    'sqlite3stmt::getsql' => [
      0 => 'false|string',
      'expanded=' => 'bool',
    ],
  ],
  'changed' => [
    'amqpbasicproperties::getappid' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpbasicproperties::getclusterid' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpbasicproperties::getcontentencoding' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpbasicproperties::getcontenttype' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpbasicproperties::getcorrelationid' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpbasicproperties::getexpiration' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpbasicproperties::getmessageid' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpbasicproperties::getreplyto' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpbasicproperties::gettimestamp' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'int|null',
      ],
    ],
    'amqpbasicproperties::gettype' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpbasicproperties::getuserid' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpchannel::basicrecover' => [
      'old' => [
        0 => 'mixed',
        'requeue=' => 'bool',
      ],
      'new' => [
        0 => 'void',
        'requeue=' => 'bool',
      ],
    ],
    'amqpchannel::committransaction' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'void',
      ],
    ],
    'amqpchannel::qos' => [
      'old' => [
        0 => 'bool',
        'size' => 'int',
        'count' => 'int',
        'global=' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'size' => 'int',
        'count' => 'int',
        'global=' => 'bool',
      ],
    ],
    'amqpchannel::rollbacktransaction' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'void',
      ],
    ],
    'amqpchannel::setconfirmcallback' => [
      'old' => [
        0 => 'mixed',
        'ack_callback' => 'callable[impure]|null',
        'nack_callback=' => 'callable[impure]|null',
      ],
      'new' => [
        0 => 'void',
        'ackCallback' => 'callable[impure]|null',
        'nackCallback=' => 'callable[impure]|null',
      ],
    ],
    'amqpchannel::setprefetchcount' => [
      'old' => [
        0 => 'bool',
        'count' => 'int',
      ],
      'new' => [
        0 => 'void',
        'count' => 'int',
      ],
    ],
    'amqpchannel::setprefetchsize' => [
      'old' => [
        0 => 'bool',
        'size' => 'int',
      ],
      'new' => [
        0 => 'void',
        'size' => 'int',
      ],
    ],
    'amqpchannel::setreturncallback' => [
      'old' => [
        0 => 'mixed',
        'return_callback' => 'callable[impure]|null',
      ],
      'new' => [
        0 => 'void',
        'returnCallback' => 'callable[impure]|null',
      ],
    ],
    'amqpchannel::starttransaction' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'void',
      ],
    ],
    'amqpchannel::waitforbasicreturn' => [
      'old' => [
        0 => 'mixed',
        'timeout=' => 'float',
      ],
      'new' => [
        0 => 'void',
        'timeout=' => 'float',
      ],
    ],
    'amqpchannel::waitforconfirm' => [
      'old' => [
        0 => 'mixed',
        'timeout=' => 'float',
      ],
      'new' => [
        0 => 'void',
        'timeout=' => 'float',
      ],
    ],
    'amqpconnection::connect' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'void',
      ],
    ],
    'amqpconnection::disconnect' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'void',
      ],
    ],
    'amqpconnection::getcacert' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpconnection::getcert' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpconnection::getkey' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpconnection::getmaxchannels' => [
      'old' => [
        0 => 'int|null',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'amqpconnection::ispersistent' => [
      'old' => [
        0 => 'bool|null',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'amqpconnection::pconnect' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'void',
      ],
    ],
    'amqpconnection::pdisconnect' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'void',
      ],
    ],
    'amqpconnection::preconnect' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'void',
      ],
    ],
    'amqpconnection::reconnect' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'void',
      ],
    ],
    'amqpconnection::setcacert' => [
      'old' => [
        0 => 'mixed',
        'cacert' => 'string',
      ],
      'new' => [
        0 => 'void',
        'cacert' => 'null|string',
      ],
    ],
    'amqpconnection::setcert' => [
      'old' => [
        0 => 'mixed',
        'cert' => 'string',
      ],
      'new' => [
        0 => 'void',
        'cert' => 'null|string',
      ],
    ],
    'amqpconnection::sethost' => [
      'old' => [
        0 => 'bool',
        'host' => 'string',
      ],
      'new' => [
        0 => 'void',
        'host' => 'string',
      ],
    ],
    'amqpconnection::setkey' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
      ],
      'new' => [
        0 => 'void',
        'key' => 'null|string',
      ],
    ],
    'amqpconnection::setlogin' => [
      'old' => [
        0 => 'bool',
        'login' => 'string',
      ],
      'new' => [
        0 => 'void',
        'login' => 'string',
      ],
    ],
    'amqpconnection::setpassword' => [
      'old' => [
        0 => 'bool',
        'password' => 'string',
      ],
      'new' => [
        0 => 'void',
        'password' => 'string',
      ],
    ],
    'amqpconnection::setport' => [
      'old' => [
        0 => 'bool',
        'port' => 'int',
      ],
      'new' => [
        0 => 'void',
        'port' => 'int',
      ],
    ],
    'amqpconnection::setreadtimeout' => [
      'old' => [
        0 => 'bool',
        'timeout' => 'int',
      ],
      'new' => [
        0 => 'void',
        'timeout' => 'float',
      ],
    ],
    'amqpconnection::settimeout' => [
      'old' => [
        0 => 'bool',
        'timeout' => 'int',
      ],
      'new' => [
        0 => 'void',
        'timeout' => 'float',
      ],
    ],
    'amqpconnection::setverify' => [
      'old' => [
        0 => 'mixed',
        'verify' => 'bool',
      ],
      'new' => [
        0 => 'void',
        'verify' => 'bool',
      ],
    ],
    'amqpconnection::setvhost' => [
      'old' => [
        0 => 'bool',
        'vhost' => 'string',
      ],
      'new' => [
        0 => 'void',
        'vhost' => 'string',
      ],
    ],
    'amqpconnection::setwritetimeout' => [
      'old' => [
        0 => 'bool',
        'timeout' => 'int',
      ],
      'new' => [
        0 => 'void',
        'timeout' => 'float',
      ],
    ],
    'amqpenvelope::getappid' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpenvelope::getclusterid' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpenvelope::getconsumertag' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpenvelope::getcontentencoding' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpenvelope::getcontenttype' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpenvelope::getcorrelationid' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpenvelope::getdeliverytag' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'int|null',
      ],
    ],
    'amqpenvelope::getexchangename' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpenvelope::getexpiration' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpenvelope::getheader' => [
      'old' => [
        0 => 'false|string',
        'name' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'headerName' => 'string',
      ],
    ],
    'amqpenvelope::getmessageid' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpenvelope::getreplyto' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpenvelope::gettimestamp' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'int|null',
      ],
    ],
    'amqpenvelope::gettype' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpenvelope::getuserid' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpenvelope::hasheader' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'headerName' => 'string',
      ],
    ],
    'amqpexchange::bind' => [
      'old' => [
        0 => 'bool',
        'exchange_name' => 'string',
        'routing_key' => 'string',
        'flags=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'void',
        'exchangeName' => 'string',
        'routingKey=' => 'null|string',
        'arguments=' => 'array<array-key, mixed>',
      ],
    ],
    'amqpexchange::declareexchange' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'void',
      ],
    ],
    'amqpexchange::delete' => [
      'old' => [
        0 => 'bool',
        'exchange_name=' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'exchangeName=' => 'null|string',
        'flags=' => 'int|null',
      ],
    ],
    'amqpexchange::getargument' => [
      'old' => [
        0 => 'false|int|string',
        'argument' => 'string',
      ],
      'new' => [
        0 => 'false|int|string',
        'argumentName' => 'string',
      ],
    ],
    'amqpexchange::getname' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpexchange::gettype' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpexchange::hasargument' => [
      'old' => [
        0 => 'bool',
        'argument' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'argumentName' => 'string',
      ],
    ],
    'amqpexchange::publish' => [
      'old' => [
        0 => 'bool',
        'message' => 'string',
        'routing_key=' => 'string',
        'flags=' => 'int',
        'headers=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'void',
        'message' => 'string',
        'routingKey=' => 'null|string',
        'flags=' => 'int|null',
        'headers=' => 'array<array-key, mixed>',
      ],
    ],
    'amqpexchange::setargument' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'value' => 'int|string',
      ],
      'new' => [
        0 => 'void',
        'argumentName' => 'string',
        'argumentValue' => 'int|string',
      ],
    ],
    'amqpexchange::setarguments' => [
      'old' => [
        0 => 'bool',
        'arguments' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'void',
        'arguments' => 'array<array-key, mixed>',
      ],
    ],
    'amqpexchange::setflags' => [
      'old' => [
        0 => 'bool',
        'flags' => 'int',
      ],
      'new' => [
        0 => 'void',
        'flags' => 'int|null',
      ],
    ],
    'amqpexchange::setname' => [
      'old' => [
        0 => 'bool',
        'exchange_name' => 'string',
      ],
      'new' => [
        0 => 'void',
        'exchangeName' => 'null|string',
      ],
    ],
    'amqpexchange::settype' => [
      'old' => [
        0 => 'bool',
        'exchange_type' => 'string',
      ],
      'new' => [
        0 => 'void',
        'exchangeType' => 'null|string',
      ],
    ],
    'amqpexchange::unbind' => [
      'old' => [
        0 => 'bool',
        'exchange_name' => 'string',
        'routing_key' => 'string',
        'flags=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'void',
        'exchangeName' => 'string',
        'routingKey=' => 'null|string',
        'arguments=' => 'array<array-key, mixed>',
      ],
    ],
    'amqpqueue::ack' => [
      'old' => [
        0 => 'bool',
        'delivery_tag' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'deliveryTag' => 'int',
        'flags=' => 'int|null',
      ],
    ],
    'amqpqueue::bind' => [
      'old' => [
        0 => 'bool',
        'exchange_name' => 'string',
        'routing_key=' => 'string',
        'arguments=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'void',
        'exchangeName' => 'string',
        'routingKey=' => 'null|string',
        'arguments=' => 'array<array-key, mixed>',
      ],
    ],
    'amqpqueue::cancel' => [
      'old' => [
        0 => 'bool',
        'consumer_tag=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'consumerTag=' => 'string',
      ],
    ],
    'amqpqueue::consume' => [
      'old' => [
        0 => 'void',
        'callback' => 'callable[impure]|null',
        'flags=' => 'int',
        'consumer_tag=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'callback=' => 'callable[impure]|null',
        'flags=' => 'int|null',
        'consumerTag=' => 'null|string',
      ],
    ],
    'amqpqueue::delete' => [
      'old' => [
        0 => 'int',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'flags=' => 'int|null',
      ],
    ],
    'amqpqueue::get' => [
      'old' => [
        0 => 'AMQPEnvelope|false',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'AMQPEnvelope|null',
        'flags=' => 'int|null',
      ],
    ],
    'amqpqueue::getargument' => [
      'old' => [
        0 => 'false|int|string',
        'argument' => 'string',
      ],
      'new' => [
        0 => 'false|int|string',
        'argumentName' => 'string',
      ],
    ],
    'amqpqueue::getname' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'amqpqueue::hasargument' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'argumentName' => 'string',
      ],
    ],
    'amqpqueue::nack' => [
      'old' => [
        0 => 'bool',
        'delivery_tag' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'deliveryTag' => 'int',
        'flags=' => 'int|null',
      ],
    ],
    'amqpqueue::purge' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'amqpqueue::reject' => [
      'old' => [
        0 => 'bool',
        'delivery_tag' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'deliveryTag' => 'int',
        'flags=' => 'int|null',
      ],
    ],
    'amqpqueue::setargument' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'value' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'argumentName' => 'string',
        'argumentValue' => 'mixed',
      ],
    ],
    'amqpqueue::setarguments' => [
      'old' => [
        0 => 'bool',
        'arguments' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'void',
        'arguments' => 'array<array-key, mixed>',
      ],
    ],
    'amqpqueue::setflags' => [
      'old' => [
        0 => 'bool',
        'flags' => 'int',
      ],
      'new' => [
        0 => 'void',
        'flags' => 'int|null',
      ],
    ],
    'amqpqueue::setname' => [
      'old' => [
        0 => 'bool',
        'queue_name' => 'string',
      ],
      'new' => [
        0 => 'void',
        'name' => 'string',
      ],
    ],
    'amqpqueue::unbind' => [
      'old' => [
        0 => 'bool',
        'exchange_name' => 'string',
        'routing_key=' => 'string',
        'arguments=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'void',
        'exchangeName' => 'string',
        'routingKey=' => 'null|string',
        'arguments=' => 'array<array-key, mixed>',
      ],
    ],
    'amqptimestamp::__construct' => [
      'old' => [
        0 => 'void',
        'timestamp=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'timestamp' => 'float',
      ],
    ],
    'amqptimestamp::gettimestamp' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'float',
      ],
    ],
    'array_merge' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        '...arrays=' => 'array<array-key, mixed>',
      ],
    ],
    'array_merge_recursive' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        '...arrays=' => 'array<array-key, mixed>',
      ],
    ],
    'arrayiterator::__construct' => [
      'old' => [
        0 => 'void',
        'array=' => 'array<array-key, mixed>|object',
        'ar_flags=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'array=' => 'array<array-key, mixed>|object',
        'flags=' => 'int',
      ],
    ],
    'arrayobject::exchangearray' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'array' => 'array<array-key, mixed>|object',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'input' => 'array<array-key, mixed>|object',
      ],
    ],
    'domdocument::createprocessinginstruction' => [
      'old' => [
        0 => 'DOMProcessingInstruction|false',
        'target' => 'string',
        'data' => 'string',
      ],
      'new' => [
        0 => 'DOMProcessingInstruction|false',
        'target' => 'string',
        'data=' => 'string',
      ],
    ],
    'domdocument::importnode' => [
      'old' => [
        0 => 'DOMNode|false',
        'importedNode' => 'DOMNode',
        'deep' => 'bool',
      ],
      'new' => [
        0 => 'DOMNode|false',
        'importedNode' => 'DOMNode',
        'deep=' => 'bool',
      ],
    ],
    'domimplementation::createdocument' => [
      'old' => [
        0 => 'DOMDocument|false',
        'namespaceURI' => 'string',
        'qualifiedName' => 'string',
        'docType' => 'DOMDocumentType',
      ],
      'new' => [
        0 => 'DOMDocument|false',
        'namespaceURI' => 'string',
        'qualifiedName' => 'string',
        'docType=' => 'DOMDocumentType',
      ],
    ],
    'gzread' => [
      'old' => [
        0 => '0|string',
        'fp' => 'resource',
        'length' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'fp' => 'resource',
        'length' => 'int',
      ],
    ],
    'imagecopymerge' => [
      'old' => [
        0 => 'bool',
        'src_im' => 'resource',
        'dst_im' => 'resource',
        'dst_x' => 'int',
        'dst_y' => 'int',
        'src_x' => 'int',
        'src_y' => 'int',
        'src_w' => 'int',
        'src_h' => 'int',
        'pct' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'dst_im' => 'resource',
        'src_im' => 'resource',
        'dst_x' => 'int',
        'dst_y' => 'int',
        'src_x' => 'int',
        'src_y' => 'int',
        'src_w' => 'int',
        'src_h' => 'int',
        'pct' => 'int',
      ],
    ],
    'imagecopymergegray' => [
      'old' => [
        0 => 'bool',
        'src_im' => 'resource',
        'dst_im' => 'resource',
        'dst_x' => 'int',
        'dst_y' => 'int',
        'src_x' => 'int',
        'src_y' => 'int',
        'src_w' => 'int',
        'src_h' => 'int',
        'pct' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'dst_im' => 'resource',
        'src_im' => 'resource',
        'dst_x' => 'int',
        'dst_y' => 'int',
        'src_x' => 'int',
        'src_y' => 'int',
        'src_w' => 'int',
        'src_h' => 'int',
        'pct' => 'int',
      ],
    ],
    'locale::lookup' => [
      'old' => [
        0 => 'null|string',
        'langtag' => 'array<array-key, mixed>',
        'locale' => 'string',
        'canonicalize=' => 'bool',
        'default=' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'langtag' => 'array<array-key, mixed>',
        'locale' => 'string',
        'canonicalize=' => 'bool',
        'default=' => 'null|string',
      ],
    ],
    'locale_lookup' => [
      'old' => [
        0 => 'null|string',
        'langtag' => 'array<array-key, mixed>',
        'locale' => 'string',
        'canonicalize=' => 'bool',
        'def=' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'langtag' => 'array<array-key, mixed>',
        'locale' => 'string',
        'canonicalize=' => 'bool',
        'def=' => 'null|string',
      ],
    ],
    'mongodb\\driver\\cursor::getid' => [
      'old' => [
        0 => 'MongoDB\\Driver\\CursorId',
      ],
      'new' => [
        0 => 'MongoDB\\BSON\\Int64',
        'asInt64=' => 'bool',
      ],
    ],
    'mysqli_get_client_version' => [
      'old' => [
        0 => 'int',
        'link' => 'mixed',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'openssl_random_pseudo_bytes' => [
      'old' => [
        0 => 'false|string',
        'length' => 'int',
        '&w result_is_strong=' => 'bool',
      ],
      'new' => [
        0 => 'string',
        'length' => 'int',
        '&w result_is_strong=' => 'bool',
      ],
    ],
    'pack' => [
      'old' => [
        0 => 'false|string',
        'format' => 'string',
        '...args' => 'mixed',
      ],
      'new' => [
        0 => 'false|string',
        'format' => 'string',
        '...args=' => 'mixed',
      ],
    ],
    'password_get_info' => [
      'old' => [
        0 => 'array{algo: int, algoName: string, options: array<string, mixed>}',
        'hash' => 'string',
      ],
      'new' => [
        0 => 'array{algo: null|string, algoName: string, options: array<string, mixed>}',
        'hash' => 'string',
      ],
    ],
    'password_hash' => [
      'old' => [
        0 => 'false|string',
        'password' => 'string',
        'algo' => 'int',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|string',
        'password' => 'string',
        'algo' => 'int|null|string',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'password_needs_rehash' => [
      'old' => [
        0 => 'bool',
        'hash' => 'string',
        'algo' => 'int',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'hash' => 'string',
        'algo' => 'int|null|string',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'preg_replace_callback' => [
      'old' => [
        0 => 'null|string',
        'regex' => 'array<array-key, mixed>|string',
        'callback' => 'callable[impure](array<array-key, string>):string',
        'subject' => 'string',
        'limit=' => 'int',
        '&w count=' => 'int',
      ],
      'new' => [
        0 => 'null|string',
        'regex' => 'array<array-key, mixed>|string',
        'callback' => 'callable[impure](array<array-key, string>):string',
        'subject' => 'string',
        'limit=' => 'int',
        '&w count=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'preg_replace_callback\'1' => [
      'old' => [
        0 => 'array<array-key, string>|null',
        'pattern' => 'array<array-key, mixed>|string',
        'callback' => 'callable[impure](array<array-key, string>):string',
        'subject' => 'array<array-key, string>',
        'limit=' => 'int',
        '&w count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, string>|null',
        'pattern' => 'array<array-key, mixed>|string',
        'callback' => 'callable[impure](array<array-key, string>):string',
        'subject' => 'array<array-key, string>',
        'limit=' => 'int',
        '&w count=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'preg_replace_callback_array' => [
      'old' => [
        0 => 'null|string',
        'pattern' => 'array<string, callable[impure](array<array-key, mixed>):string>',
        'subject' => 'string',
        'limit=' => 'int',
        '&w count=' => 'int',
      ],
      'new' => [
        0 => 'null|string',
        'pattern' => 'array<string, callable[impure](array<array-key, mixed>):string>',
        'subject' => 'string',
        'limit=' => 'int',
        '&w count=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'preg_replace_callback_array\'1' => [
      'old' => [
        0 => 'array<array-key, string>|null',
        'pattern' => 'array<string, callable[impure](array<array-key, mixed>):string>',
        'subject' => 'array<array-key, string>',
        'limit=' => 'int',
        '&w count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, string>|null',
        'pattern' => 'array<string, callable[impure](array<array-key, mixed>):string>',
        'subject' => 'array<array-key, string>',
        'limit=' => 'int',
        '&w count=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'proc_open' => [
      'old' => [
        0 => 'false|resource',
        'command' => 'string',
        'descriptorspec' => 'array<array-key, mixed>',
        '&w pipes' => 'array<array-key, resource>',
        'cwd=' => 'null|string',
        'env=' => 'array<array-key, mixed>|null',
        'other_options=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'false|resource',
        'command' => 'array<array-key, mixed>|string',
        'descriptorspec' => 'array<array-key, mixed>',
        '&w pipes' => 'array<array-key, resource>',
        'cwd=' => 'null|string',
        'env=' => 'array<array-key, mixed>|null',
        'other_options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'recursivearrayiterator::__construct' => [
      'old' => [
        0 => 'void',
        'array=' => 'array<array-key, mixed>|object',
        'ar_flags=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'array=' => 'array<array-key, mixed>|object',
        'flags=' => 'int',
      ],
    ],
    'redis::hset' => [
      'old' => [
        0 => 'false|int',
        'key' => 'string',
        'member' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'key' => 'string',
        '...fields_and_vals=' => 'string',
      ],
    ],
    'reflectionmethod::getclosure' => [
      'old' => [
        0 => 'Closure[impure]|null',
        'object' => 'object',
      ],
      'new' => [
        0 => 'Closure[impure]|null',
        'object=' => 'object',
      ],
    ],
    'spldoublylinkedlist::setiteratormode' => [
      'old' => [
        0 => 'int',
        'flags' => 'int',
      ],
      'new' => [
        0 => 'int',
        'mode' => 'int',
      ],
    ],
    'splfileobject::fwrite' => [
      'old' => [
        0 => 'int',
        'str' => 'string',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'str' => 'string',
        'length=' => 'int',
      ],
    ],
    'splfixedarray::fromarray' => [
      'old' => [
        0 => 'SplFixedArray',
        'data' => 'array<array-key, mixed>',
        'save_indexes=' => 'bool',
      ],
      'new' => [
        0 => 'SplFixedArray',
        'array' => 'array<array-key, mixed>',
        'save_indexes=' => 'bool',
      ],
    ],
    'splmaxheap::compare' => [
      'old' => [
        0 => 'int',
        'a' => 'mixed',
        'b' => 'mixed',
      ],
      'new' => [
        0 => 'int',
        'value1' => 'mixed',
        'value2' => 'mixed',
      ],
    ],
    'splminheap::compare' => [
      'old' => [
        0 => 'int',
        'a' => 'mixed',
        'b' => 'mixed',
      ],
      'new' => [
        0 => 'int',
        'value1' => 'mixed',
        'value2' => 'mixed',
      ],
    ],
    'splobjectstorage::attach' => [
      'old' => [
        0 => 'void',
        'object' => 'object',
        'inf=' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'object' => 'object',
        'data=' => 'mixed',
      ],
    ],
    'splobjectstorage::offsetset' => [
      'old' => [
        0 => 'void',
        'object' => 'object',
        'inf=' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'object' => 'object',
        'data=' => 'mixed',
      ],
    ],
    'splobserver::update' => [
      'old' => [
        0 => 'void',
        'SplSubject' => 'SplSubject',
      ],
      'new' => [
        0 => 'void',
        'subject' => 'SplSubject',
      ],
    ],
    'splpriorityqueue::compare' => [
      'old' => [
        0 => 'int',
        'a' => 'mixed',
        'b' => 'mixed',
      ],
      'new' => [
        0 => 'int',
        'value1' => 'mixed',
        'value2' => 'mixed',
      ],
    ],
    'splqueue::setiteratormode' => [
      'old' => [
        0 => 'int',
        'flags' => 'int',
      ],
      'new' => [
        0 => 'int',
        'mode' => 'int',
      ],
    ],
    'splstack::setiteratormode' => [
      'old' => [
        0 => 'int',
        'flags' => 'int',
      ],
      'new' => [
        0 => 'int',
        'mode' => 'int',
      ],
    ],
    'splsubject::attach' => [
      'old' => [
        0 => 'void',
        'SplObserver' => 'SplObserver',
      ],
      'new' => [
        0 => 'void',
        'observer' => 'SplObserver',
      ],
    ],
    'splsubject::detach' => [
      'old' => [
        0 => 'void',
        'SplObserver' => 'SplObserver',
      ],
      'new' => [
        0 => 'void',
        'observer' => 'SplObserver',
      ],
    ],
    'spltempfileobject::fwrite' => [
      'old' => [
        0 => 'int',
        'str' => 'string',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'str' => 'string',
        'length=' => 'int',
      ],
    ],
    'stream_context_set_option' => [
      'old' => [
        0 => 'bool',
        'stream_or_context' => 'mixed',
        'wrappername' => 'string',
        'optionname' => 'string',
        'value' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'stream_or_context' => 'mixed',
        'wrappername' => 'string',
        'optionname=' => 'string',
        'value=' => 'mixed',
      ],
    ],
    'strip_tags' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'allowable_tags=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'str' => 'string',
        'allowable_tags=' => 'list<non-empty-string>|string',
      ],
    ],
    'tidy_get_head' => [
      'old' => [
        0 => 'null|tidyNode',
      ],
      'new' => [
        0 => 'null|tidyNode',
        'object' => 'tidy',
      ],
    ],
    'tidy_get_html' => [
      'old' => [
        0 => 'null|tidyNode',
      ],
      'new' => [
        0 => 'null|tidyNode',
        'object' => 'tidy',
      ],
    ],
    'tidy_get_root' => [
      'old' => [
        0 => 'null|tidyNode',
      ],
      'new' => [
        0 => 'null|tidyNode',
        'object' => 'tidy',
      ],
    ],
    'tidy_getopt' => [
      'old' => [
        0 => 'bool|int|string',
        'option' => 'string',
      ],
      'new' => [
        0 => 'bool|int|string',
        'object' => 'tidy',
        'option' => 'string',
      ],
    ],
    'unserialize' => [
      'old' => [
        0 => 'mixed',
        'variable_representation' => 'string',
        'allowed_classes=' => 'array{allowed_classes?: array<array-key, class-string>|bool}',
      ],
      'new' => [
        0 => 'mixed',
        'variable_representation' => 'string',
        'allowed_classes=' => 'array{allowed_classes?: array<array-key, class-string>|bool, max_depth?: int}',
      ],
    ],
  ],
  'removed' => [
    'reflectionfunctionabstract::export' => [
      0 => 'null|string',
    ],
    'reflector::export' => [
      0 => 'null|string',
    ],
  ],
];