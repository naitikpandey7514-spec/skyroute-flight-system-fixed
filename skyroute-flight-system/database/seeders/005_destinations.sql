-- Seed: four reference airports used as nearby airports (coordinates to be verified before production use),
-- destinations, and attractions. Budgets are illustrative estimates in INR per person per day.
INSERT INTO airports (iata_code, icao_code, name, city, state, country, latitude, longitude, time_zone) VALUES
('UDR', 'VARP', 'Maharana Pratap Airport', 'Udaipur', 'Rajasthan', 'India', 24.617700, 73.896100, 'Asia/Kolkata'),
('KUU', 'VIBK', 'Kullu-Manali (Bhuntar) Airport', 'Kullu', 'Himachal Pradesh', 'India', 31.876700, 77.154400, 'Asia/Kolkata'),
('CDG', 'LFPG', 'Paris Charles de Gaulle Airport', 'Paris', NULL, 'France', 49.009700, 2.547900, 'Europe/Paris'),
('DPS', 'WADD', 'Ngurah Rai International Airport', 'Denpasar', 'Bali', 'Indonesia', -8.748200, 115.167000, 'Asia/Makassar')
ON CONFLICT (iata_code) DO NOTHING;

INSERT INTO travel_destinations (slug, name, country, region, description, best_time, min_days, max_days,
                                 budget_per_day_min, budget_per_day_max, nearby_airport_id, tags)
SELECT v.slug, v.name, v.country, v.region, v.description, v.best_time, v.min_days, v.max_days,
       v.bmin, v.bmax, ap.id, v.tags::varchar[]
FROM (VALUES
 ('goa', 'Goa', 'India', 'Goa', 'Palm-lined beaches, Portuguese-era churches, and a relaxed coastal pace.', 'November to February', 3, 7, 3000, 7000, 'GOI', ARRAY['beaches','heritage','food','city']::text[]),
 ('kashmir', 'Kashmir', 'India', 'Jammu and Kashmir', 'Lakes, gardens, and mountain meadows in the Himalayas.', 'April to October; winter for snow', 3, 7, 3000, 6000, 'SXR', ARRAY['nature','heritage','adventure']::text[]),
 ('jaipur', 'Jaipur', 'India', 'Rajasthan', 'The Pink City: forts, palaces, bazaars, and Rajasthani cuisine.', 'October to March', 2, 4, 2000, 5000, 'JAI', ARRAY['heritage','shopping','food','city']::text[]),
 ('udaipur', 'Udaipur', 'India', 'Rajasthan', 'Lakeside palaces and sunset boat rides in the City of Lakes.', 'October to March', 2, 4, 2500, 6000, 'UDR', ARRAY['heritage','nature','food']::text[]),
 ('kerala', 'Kerala', 'India', 'Kerala', 'Backwaters, tea hills, and slow houseboat travel.', 'September to March', 4, 7, 3000, 7000, 'COK', ARRAY['nature','beaches','food','spiritual']::text[]),
 ('manali', 'Manali', 'India', 'Himachal Pradesh', 'Pine forests, river valleys, and access to high Himalayan passes.', 'March to June; October to February for snow', 3, 6, 2500, 6000, 'KUU', ARRAY['nature','adventure']::text[]),
 ('varanasi', 'Varanasi', 'India', 'Uttar Pradesh', 'Ghats on the Ganga, ancient temples, and early-morning boat rides.', 'October to March', 2, 4, 1500, 4000, 'VNS', ARRAY['spiritual','heritage','food']::text[]),
 ('mumbai', 'Mumbai', 'India', 'Maharashtra', 'Colonial architecture, sea-front promenades, and street food.', 'November to February', 2, 4, 3000, 8000, 'BOM', ARRAY['city','food','shopping','heritage']::text[]),
 ('delhi', 'Delhi', 'India', 'Delhi', 'Mughal monuments, old markets, and a lively food scene.', 'October to March', 2, 4, 2500, 6000, 'DEL', ARRAY['heritage','food','shopping','city']::text[]),
 ('bengaluru', 'Bengaluru', 'India', 'Karnataka', 'Gardens, museums, and a busy cafe and brewery culture.', 'September to February', 2, 4, 2500, 6000, 'BLR', ARRAY['city','nature','food']::text[]),
 ('andaman', 'Andaman and Nicobar Islands', 'India', 'Andaman and Nicobar Islands', 'Clear water, coral reefs, and island history.', 'October to May', 4, 7, 4000, 9000, 'IXZ', ARRAY['beaches','adventure','heritage']::text[]),
 ('singapore', 'Singapore', 'Singapore', 'Singapore', 'Gardens, hawker centres, and a compact, well-connected city.', 'Year-round', 3, 5, 8000, 16000, 'SIN', ARRAY['city','food','shopping','nature']::text[]),
 ('dubai', 'Dubai', 'United Arab Emirates', 'Dubai', 'Skyscrapers, desert excursions, and large shopping districts.', 'November to March', 3, 5, 9000, 18000, 'DXB', ARRAY['city','shopping','adventure']::text[]),
 ('bangkok', 'Bangkok', 'Thailand', 'Bangkok', 'Temples, river markets, and street food.', 'November to February', 3, 5, 4000, 9000, 'BKK', ARRAY['city','heritage','food','spiritual']::text[]),
 ('london', 'London', 'United Kingdom', 'England', 'Museums, royal parks, and historic landmarks.', 'May to September', 3, 6, 12000, 25000, 'LHR', ARRAY['city','heritage','shopping']::text[]),
 ('paris', 'Paris', 'France', 'Ile-de-France', 'Museums, boulevards, and cafe culture.', 'April to June; September to October', 3, 5, 12000, 24000, 'CDG', ARRAY['city','heritage','food']::text[]),
 ('bali', 'Bali', 'Indonesia', 'Bali', 'Rice terraces, temples, and surf beaches.', 'April to October', 4, 7, 4000, 9000, 'DPS', ARRAY['nature','beaches','spiritual','adventure']::text[])
) AS v(slug, name, country, region, description, best_time, min_days, max_days, bmin, bmax, nearby, tags)
LEFT JOIN airports ap ON ap.iata_code = v.nearby
ON CONFLICT (slug) DO NOTHING;

INSERT INTO destination_attractions (destination_id, name, description, tags, typical_minutes, sort_order)
SELECT d.id, v.name, v.description, v.tags::varchar[], v.minutes, v.ord
FROM (VALUES
 ('goa', 'Baga and Calangute beaches', 'Long sandy beaches with shacks, water sports, and sunset walks.', ARRAY['beaches','food']::text[], 180, 1),
 ('goa', 'Old Goa churches', 'Historic churches of the Portuguese era, a UNESCO World Heritage site.', ARRAY['heritage']::text[], 120, 2),
 ('goa', 'Fort Aguada', 'A 17th-century fort with views over the Arabian Sea.', ARRAY['heritage','beaches']::text[], 90, 3),
 ('kashmir', 'Dal Lake shikara ride', 'A slow boat ride through the lake, with floating gardens in view.', ARRAY['nature']::text[], 120, 1),
 ('kashmir', 'Mughal gardens of Srinagar', 'Terraced gardens with fountains and chinar trees.', ARRAY['heritage','nature']::text[], 90, 2),
 ('kashmir', 'Gulmarg meadows', 'High meadows, ski slopes in winter, and cable car rides.', ARRAY['adventure','nature']::text[], 240, 3),
 ('jaipur', 'Amber Fort', 'A hilltop fort palace reached by road, elephant rides, and courtyards.', ARRAY['heritage']::text[], 180, 1),
 ('jaipur', 'Hawa Mahal', 'The Palace of Winds, with its latticed windows over the old city.', ARRAY['heritage']::text[], 60, 2),
 ('jaipur', 'Johari Bazaar', 'Traditional jewellery, textiles, and bangles.', ARRAY['shopping']::text[], 120, 3),
 ('udaipur', 'City Palace', 'A palace complex on the shore of Lake Pichola.', ARRAY['heritage']::text[], 150, 1),
 ('udaipur', 'Lake Pichola boat ride', 'Sunset cruises around the lake and island palaces.', ARRAY['nature']::text[], 90, 2),
 ('udaipur', 'Sajjangarh Monsoon Palace', 'A hilltop palace with wide views at sunset.', ARRAY['heritage','nature']::text[], 90, 3),
 ('kerala', 'Alleppey backwaters', 'Houseboat cruises through canals, paddy fields, and coconut groves.', ARRAY['nature']::text[], 300, 1),
 ('kerala', 'Munnar tea estates', 'Hill-station views over rolling tea plantations.', ARRAY['nature','adventure']::text[], 240, 2),
 ('kerala', 'Kathakali performance', 'Traditional dance-drama, usually staged in the evening.', ARRAY['heritage','spiritual']::text[], 120, 3),
 ('manali', 'Solang Valley', 'Mountain views and adventure activities in season.', ARRAY['adventure','nature']::text[], 240, 1),
 ('manali', 'Old Manali village', 'Wooden houses, cafes, and a hillside temple walk.', ARRAY['heritage','food']::text[], 120, 2),
 ('manali', 'Vashisht hot springs', 'Natural hot springs near the village.', ARRAY['nature','spiritual']::text[], 90, 3),
 ('varanasi', 'Dashashwamedh Ghat ceremony', 'The evening aarti ceremony on the Ganga.', ARRAY['spiritual']::text[], 90, 1),
 ('varanasi', 'Sunrise boat ride', 'Early-morning boats along the ghats.', ARRAY['spiritual','nature']::text[], 90, 2),
 ('varanasi', 'Kashi Vishwanath temple', 'One of the most visited Shiva temples in India.', ARRAY['spiritual','heritage']::text[], 90, 3),
 ('mumbai', 'Gateway of India', 'Colonial-era arch on the waterfront.', ARRAY['heritage']::text[], 60, 1),
 ('mumbai', 'Marine Drive promenade', 'A sea-front walk, best in the evening.', ARRAY['city','nature']::text[], 90, 2),
 ('mumbai', 'Crawford Market', 'A historic market for spices, fruit, and souvenirs.', ARRAY['shopping','food']::text[], 90, 3),
 ('delhi', 'Red Fort', 'A Mughal fort complex in Old Delhi.', ARRAY['heritage']::text[], 120, 1),
 ('delhi', 'Qutub Minar', 'A 12th-century minaret and surrounding ruins.', ARRAY['heritage']::text[], 90, 2),
 ('delhi', 'Chandni Chowk food walk', 'Street food and spice shops in the old market.', ARRAY['food','shopping']::text[], 150, 3),
 ('bengaluru', 'Lalbagh Botanical Garden', 'Large gardens with a glasshouse and rock formations.', ARRAY['nature']::text[], 120, 1),
 ('bengaluru', 'Cubbon Park', 'A central park with museums and walking paths.', ARRAY['nature','heritage']::text[], 90, 2),
 ('bengaluru', 'Brewery and cafe district', 'Evening breweries and neighbourhood cafes.', ARRAY['food','city']::text[], 120, 3),
 ('andaman', 'Radhanagar Beach', 'Consistently rated among the best beaches in India.', ARRAY['beaches']::text[], 180, 1),
 ('andaman', 'Cellular Jail', 'A former colonial prison with a sound and light show.', ARRAY['heritage']::text[], 120, 2),
 ('andaman', 'Snorkelling at Havelock', 'Guided snorkelling trips over coral reefs, weather permitting.', ARRAY['adventure','beaches']::text[], 240, 3),
 ('singapore', 'Gardens by the Bay', 'Conservatories and the Supertree Grove.', ARRAY['nature','city']::text[], 180, 1),
 ('singapore', 'Hawker centre dinner', 'Local food courts such as Maxwell or Newton.', ARRAY['food']::text[], 90, 2),
 ('singapore', 'Marina Bay promenade', 'Waterfront walk with views of the skyline.', ARRAY['city']::text[], 90, 3),
 ('dubai', 'Burj Khalifa observation deck', 'Views from one of the tallest buildings in the world.', ARRAY['city']::text[], 90, 1),
 ('dubai', 'Desert safari', 'Dune drives and an evening at a desert camp.', ARRAY['adventure','nature']::text[], 300, 2),
 ('dubai', 'Old Dubai and the creek', 'Traditional wind towers, souks, and abra boat rides.', ARRAY['heritage','shopping']::text[], 180, 3),
 ('bangkok', 'Grand Palace and Wat Phra Kaew', 'Royal palace complex with a temple of the Emerald Buddha.', ARRAY['heritage','spiritual']::text[], 180, 1),
 ('bangkok', 'Chao Phraya river cruise', 'Boat ride past temples and riverside districts.', ARRAY['city','nature']::text[], 120, 2),
 ('bangkok', 'Chatuchak Weekend Market', 'A large weekend market for crafts, food, and clothing.', ARRAY['shopping','food']::text[], 180, 3),
 ('london', 'British Museum', 'Collections from around the world; free general admission.', ARRAY['heritage']::text[], 180, 1),
 ('london', 'Hyde Park and Kensington Gardens', 'Royal parks for walks and boating in season.', ARRAY['nature']::text[], 150, 2),
 ('london', 'Tower of London', 'A historic fortress and the Crown Jewels.', ARRAY['heritage']::text[], 150, 3),
 ('paris', 'Louvre Museum', 'One of the largest art museums in the world.', ARRAY['heritage']::text[], 210, 1),
 ('paris', 'Seine riverside walk', 'Bridges, bookstalls, and views of Notre-Dame.', ARRAY['city']::text[], 120, 2),
 ('paris', 'Montmartre', 'Hilltop streets, the Sacre-Coeur basilica, and cafes.', ARRAY['city','food','heritage']::text[], 150, 3),
 ('bali', 'Ubud rice terraces', 'Terraced fields and village walks near Ubud.', ARRAY['nature']::text[], 180, 1),
 ('bali', 'Uluwatu Temple', 'A clifftop temple with sunset views and a traditional dance performance.', ARRAY['spiritual','heritage']::text[], 150, 2),
 ('bali', 'Seminyak beaches', 'Sandy beaches with surf schools and beach clubs.', ARRAY['beaches','food']::text[], 180, 3)
) AS v(slug, name, description, tags, minutes, ord)
JOIN travel_destinations d ON d.slug = v.slug
ON CONFLICT (destination_id, name) DO NOTHING;
