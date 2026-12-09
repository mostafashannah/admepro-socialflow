-- Product photos per client (Brand Guidelines → Products), used by Yahia and Ziad. Run once as MySQL root.
ALTER TABLE client_knowledge ADD COLUMN products MEDIUMTEXT NULL;
