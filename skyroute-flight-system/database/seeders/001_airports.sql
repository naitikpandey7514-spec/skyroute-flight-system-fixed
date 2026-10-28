-- Seed: airports used by the search form. Idempotent (safe to re-run).
-- IATA codes and names are standard public references. Coordinates are approximate reference points
-- for route distance estimates and MUST be verified against an authoritative source before production use.
INSERT INTO airports (iata_code, icao_code, name, city, state, country, latitude, longitude, time_zone) VALUES
('DEL', 'VIDP', 'Indira Gandhi International Airport', 'New Delhi', 'Delhi', 'India', 28.556200, 77.100000, 'Asia/Kolkata'),
('BOM', 'VABB', 'Chhatrapati Shivaji Maharaj International Airport', 'Mumbai', 'Maharashtra', 'India', 19.089600, 72.865600, 'Asia/Kolkata'),
('BLR', 'VOBL', 'Kempegowda International Airport', 'Bengaluru', 'Karnataka', 'India', 13.198600, 77.706600, 'Asia/Kolkata'),
('MAA', 'VOMM', 'Chennai International Airport', 'Chennai', 'Tamil Nadu', 'India', 12.994100, 80.170900, 'Asia/Kolkata'),
('HYD', 'VOHS', 'Rajiv Gandhi International Airport', 'Hyderabad', 'Telangana', 'India', 17.240300, 78.429400, 'Asia/Kolkata'),
('AMD', 'VAAH', 'Sardar Vallabhbhai Patel International Airport', 'Ahmedabad', 'Gujarat', 'India', 23.077200, 72.634700, 'Asia/Kolkata'),
('CCU', 'VECC', 'Netaji Subhas Chandra Bose International Airport', 'Kolkata', 'West Bengal', 'India', 22.654700, 88.446700, 'Asia/Kolkata'),
('COK', 'VOCI', 'Cochin International Airport', 'Kochi', 'Kerala', 'India', 10.152000, 76.401900, 'Asia/Kolkata'),
('GOI', 'VOGA', 'Goa International Airport (Dabolim)', 'Goa', 'Goa', 'India', 15.380800, 73.831400, 'Asia/Kolkata'),
('PNQ', 'VAPO', 'Pune Airport', 'Pune', 'Maharashtra', 'India', 18.582100, 73.919700, 'Asia/Kolkata'),
('JAI', 'VIJP', 'Jaipur International Airport', 'Jaipur', 'Rajasthan', 'India', 26.824200, 75.812200, 'Asia/Kolkata'),
('LKO', 'VILK', 'Chaudhary Charan Singh International Airport', 'Lucknow', 'Uttar Pradesh', 'India', 26.760600, 80.889300, 'Asia/Kolkata'),
('VNS', 'VEBN', 'Lal Bahadur Shastri Airport', 'Varanasi', 'Uttar Pradesh', 'India', 25.452400, 82.859300, 'Asia/Kolkata'),
('SXR', 'VISR', 'Sheikh ul-Alam International Airport', 'Srinagar', 'Jammu and Kashmir', 'India', 33.987100, 74.774200, 'Asia/Kolkata'),
('GAU', 'VEGT', 'Lokpriya Gopinath Bordoloi International Airport', 'Guwahati', 'Assam', 'India', 26.106100, 91.585900, 'Asia/Kolkata'),
('BBI', 'VEBH', 'Biju Patnaik International Airport', 'Bhubaneswar', 'Odisha', 'India', 20.244400, 85.817800, 'Asia/Kolkata'),
('IDR', 'VAID', 'Devi Ahilyabai Holkar Airport', 'Indore', 'Madhya Pradesh', 'India', 22.721800, 75.801100, 'Asia/Kolkata'),
('ATQ', 'VIAR', 'Sri Guru Ram Dass Jee International Airport', 'Amritsar', 'Punjab', 'India', 31.709600, 74.797300, 'Asia/Kolkata'),
('IXZ', 'VOPB', 'Veer Savarkar International Airport', 'Port Blair', 'Andaman and Nicobar Islands', 'India', 11.641200, 92.729700, 'Asia/Kolkata'),
('TRV', 'VOTV', 'Trivandrum International Airport', 'Thiruvananthapuram', 'Kerala', 'India', 8.482100, 76.920100, 'Asia/Kolkata'),
('DXB', 'OMDB', 'Dubai International Airport', 'Dubai', 'Dubai', 'United Arab Emirates', 25.253200, 55.365700, 'Asia/Dubai'),
('SIN', 'WSSS', 'Singapore Changi Airport', 'Singapore', NULL, 'Singapore', 1.364400, 103.991500, 'Asia/Singapore'),
('LHR', 'EGLL', 'London Heathrow Airport', 'London', 'England', 'United Kingdom', 51.470000, -0.454300, 'Europe/London'),
('BKK', 'VTBS', 'Suvarnabhumi Airport', 'Bangkok', NULL, 'Thailand', 13.690000, 100.750100, 'Asia/Bangkok'),
('DOH', 'OTHH', 'Hamad International Airport', 'Doha', NULL, 'Qatar', 25.273100, 51.608100, 'Asia/Qatar')
ON CONFLICT (iata_code) DO NOTHING;
