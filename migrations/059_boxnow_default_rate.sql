-- 059: BoxNow's out-of-the-box locker price drops from 3.99 to 1.99 EUR — what a
-- locker parcel really costs (two parcels were 3.07 at the counter). Only a site
-- still on the untouched 3.99 default moves; a price an admin typed in Куриери
-- is kept. A new install gets 3.99 from 005 and this moves it to 1.99.
--
-- The admin form's "До 3 кг" box reads this row, so it shows 1.99 too.

UPDATE shipping_rates SET rate_eur = 1.99
 WHERE courier = 'boxnow' AND delivery_type = 'locker' AND rate_eur = 3.99;
