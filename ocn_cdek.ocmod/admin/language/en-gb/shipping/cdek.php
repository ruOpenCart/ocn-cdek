<?php
// Heading
$_['heading_title']        = 'OCN: CDEK';

// Text
$_['text_extension']       = 'Extensions';
$_['text_success']         = 'Success: You have modified CDEK shipping!';
$_['text_edit']            = 'Edit CDEK shipping';
$_['text_none']            = '--- None ---';
$_['text_all_zones']       = 'All zones';
$_['text_off']             = 'Do not offer';
$_['text_gram']            = 'g';
$_['text_cm']              = 'cm';
$_['text_tariff_136']      = 'Parcel: you bring it to CDEK, the buyer collects it at a point (136)';
$_['text_tariff_137']      = 'Parcel: you bring it to CDEK, a courier takes it to the buyer (137)';
$_['text_tariff_138']      = 'Parcel: a courier collects it from you, the buyer collects it at a point (138)';
$_['text_tariff_139']      = 'Parcel: a courier collects it from you and takes it to the buyer (139)';
$_['text_tariff_366']      = 'Parcel: a courier collects it from you, delivery to a parcel locker (366)';
$_['text_tariff_368']      = 'Parcel: you bring it to CDEK, delivery to a parcel locker (368)';
$_['text_tariff_480']      = 'Express: a courier collects it from you and takes it to the buyer (480)';
$_['text_tariff_481']      = 'Express: a courier collects it from you, the buyer collects it at a point (481)';
$_['text_tariff_482']      = 'Express: you bring it to CDEK, a courier takes it to the buyer (482)';
$_['text_tariff_483']      = 'Express: you bring it to CDEK, the buyer collects it at a point (483)';
$_['text_tariff_485']      = 'Express: a courier collects it from you, delivery to a parcel locker (485)';
$_['text_tariff_486']      = 'Express: you bring it to CDEK, delivery to a parcel locker (486)';

// Tab
$_['tab_general']          = 'General';
$_['tab_tariff']           = 'Tariffs and price';
$_['tab_parcel']           = 'Parcel';

// Entry
$_['entry_status']         = 'Status';
$_['entry_test']           = 'Test mode';
$_['entry_account']        = 'Account';
$_['entry_secret']         = 'Secure password';
$_['entry_from']           = 'City of sending';
$_['entry_map_key']        = 'Yandex Maps key';
$_['entry_tax_class']      = 'Tax Class';
$_['entry_geo_zone']       = 'Geo Zone';
$_['entry_sort_order']     = 'Sort Order';
$_['entry_tariff_door']    = 'To the door';
$_['entry_tariff_pvz']     = 'To a pickup point';
$_['entry_tariff_postamat'] = 'To a parcel locker';
$_['entry_period']         = 'Days of delivery in the name';
$_['entry_markup_percent'] = 'Markup';
$_['entry_markup_fixed']   = 'Added to the price';
$_['entry_free_total']     = 'Free from the total';
$_['entry_weight']         = 'Weight of a product without one';
$_['entry_length']         = 'Length';
$_['entry_width']          = 'Width';
$_['entry_height']         = 'Height';

// Help
$_['help_test']            = 'Prices from the CDEK test environment: close to real ones, no keys needed, without them the test account of the CDEK documentation is used. For a working shop turn it off and give your keys.';
$_['help_account']         = 'Account and Secure password of the keys of the integration. CDEK sends the keys by e-mail once the contract of an online shop is signed, they are also in the integration section of the CDEK account.';
$_['help_from']            = 'City of the warehouse or the CDEK point the parcels go from. Start typing and choose the city from the list.';
$_['help_map_key']         = 'Key of the JavaScript API and HTTP Geocoder from the Yandex developer dashboard (developer.tech.yandex.ru). With it the list of points gets an On the map button. Empty: the list only.';
$_['help_tariff']          = 'Choose a CDEK tariff for each way. The buyer sees only the ways CDEK can deliver to the city. For a pickup point and a parcel locker the buyer chooses the point in the checkout, it goes into the name of the shipping method of the order.';
$_['help_markup']          = 'CDEK price in rubles × (1 + markup/100) + the addition, rounded up to a ruble. Both may be negative.';
$_['help_free_total']      = 'Delivery is free from this subtotal (in the default currency). 0: never free.';
$_['help_weight']          = 'Weight of one product that has no weight.';
$_['help_size']            = 'Size of the parcel when not every product of the order has its dimensions. When all have them, the parcel is as long and as wide as the largest product and as high as the products stacked.';

// Error
$_['error_permission']     = 'Warning: You do not have permission to modify CDEK shipping!';
$_['error_keys']           = 'Give the account and the password of the integration or turn the test mode on!';
$_['error_auth']           = 'CDEK did not accept the keys: check the account and the password. Keys of the test environment and working keys are not interchangeable!';
$_['error_connection']     = 'The keys could not be checked, CDEK did not answer (%s).';
$_['error_from']           = 'Choose the city of sending from the list!';
$_['error_map_key']        = 'The Yandex Maps key is Latin letters, digits and dashes!';
$_['error_number']         = 'Give a number!';
$_['error_weight']         = 'The weight is a whole number of grams above zero!';
$_['error_length']         = 'The length is a whole number of centimetres above zero!';
$_['error_width']          = 'The width is a whole number of centimetres above zero!';
$_['error_height']         = 'The height is a whole number of centimetres above zero!';
$_['tab_version'] = 'Version';
$_['error_restore_keys'] = 'Save the connection keys in settings before enabling this extension.';
$_['text_history_keys'] = 'History and backups exclude connection keys. Restoring a backup keeps the current keys.';
