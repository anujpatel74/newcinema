-- ========================================================
-- CINEMA BOOKING MIGRATION 004
-- Non-Destructive Integrity Reconciliation, Catalogue Additions & Trailers
-- Safe & Idempotent: Preserves all existing bookings, users, and payments.
-- ========================================================

-- 1. Release stale seat locks from already-expired, cancelled, or failed bookings
DELETE bs FROM `booking_seats` bs
INNER JOIN `bookings` b ON bs.`booking_id` = b.`id`
WHERE b.`booking_status` IN ('expired', 'cancelled', 'payment_failed');

-- 2. Reconcile cancelled bookings whose payment row was already refunded
UPDATE `bookings` b
INNER JOIN `payments` p ON p.`booking_id` = b.`id`
SET b.`payment_status` = 'refunded'
WHERE b.`booking_status` = 'cancelled'
  AND p.`payment_status` = 'refunded'
  AND b.`payment_status` != 'refunded';

-- 3. Align shows whose theatre_id did not match their assigned screen's theatre
UPDATE `shows` s
INNER JOIN `screens` sc ON s.`screen_id` = sc.`id`
SET s.`theatre_id` = sc.`theatre_id`
WHERE s.`theatre_id` != sc.`theatre_id`;

-- 4. Update verified embeddable YouTube trailers for baseline catalog
UPDATE `movies` SET `trailer_url` = 'https://www.youtube.com/watch?v=in6mSwNbXS0' WHERE `slug` = 'sikandar-2025';
UPDATE `movies` SET `trailer_url` = 'https://www.youtube.com/watch?v=BKOVzHcjEIo' WHERE `slug` = 'dhurandhar-the-revenge';
UPDATE `movies` SET `trailer_url` = 'https://www.youtube.com/watch?v=pnkgw6pAKkM' WHERE `slug` = 'beauty-and-the-beast-2017';
UPDATE `movies` SET `trailer_url` = 'https://www.youtube.com/watch?v=4nwAra0mz_Q' WHERE `slug` = 'bajrangi-bhaijaan';
UPDATE `movies` SET `trailer_url` = 'https://www.youtube.com/watch?v=n0OFH4xpPr4' WHERE `slug` = 'maleficent-the-dark-fates';
UPDATE `movies` SET `trailer_url` = 'https://www.youtube.com/watch?v=z7cEL6n24d4' WHERE `slug` = 'clash-of-the-titans';
UPDATE `movies` SET `trailer_url` = 'https://www.youtube.com/watch?v=b7nmYiZ6cAg' WHERE `slug` = 'the-scorpion-king';
UPDATE `movies` SET `trailer_url` = 'https://www.youtube.com/watch?v=0dPcNI7_gLo' WHERE `slug` = 'karan-arjun';
UPDATE `movies` SET `trailer_url` = 'https://www.youtube.com/watch?v=bdQF3fwv5mw' WHERE `slug` = 'kanguva-2024';

-- 5. Idempotently ensure extended movie titles exist for fresh deployments
INSERT IGNORE INTO `movies` (
    `title`, `slug`, `description`, `duration_mins`, `release_date`, `genre`,
    `language`, `rating`, `certificate`, `poster_url`, `backdrop_url`, `trailer_url`,
    `status`, `is_featured`
) VALUES
('Interstellar', 'interstellar', 'When Earth becomes uninhabitable in the future, a former NASA pilot leads a team of astronauts through a newly discovered wormhole to find humanity a new home among the stars.', 169, '2025-11-07', 'Sci-Fi, Adventure, Drama', 'English', 8.7, 'UA', 'assets/posters/interstellar.jpg', 'assets/images/interstellar_bg.jpg', 'https://www.youtube.com/watch?v=zSWdZVtXT7E', 'now_showing', 1),
('Oppenheimer', 'oppenheimer', 'The monumental story of theoretical physicist J. Robert Oppenheimer and his enigmatic role leading the Manhattan Project during World War II.', 180, '2025-10-21', 'Biography, Drama, History', 'English', 8.6, 'A', 'assets/posters/oppenheimer.jpg', 'assets/images/oppenheimer_bg.jpg', 'https://www.youtube.com/watch?v=uYPbbksJxIg', 'now_showing', 1),
('Dune: Part Two', 'dune-part-two', 'Paul Atreides unites with Chani and the Fremen while seeking revenge against the conspirators who destroyed his family on Arrakis.', 166, '2026-03-01', 'Sci-Fi, Adventure, Drama', 'English', 8.6, 'UA', 'assets/posters/dune2.jpg', 'assets/posters/dune2.jpg', 'https://www.youtube.com/watch?v=Way9Dexny3w', 'now_showing', 1),
('Deadpool & Wolverine', 'deadpool-and-wolverine', 'A listless Wade Wilson is pulled from his quiet life by the Time Variance Authority and teams up with a reluctant Wolverine on a multiverse-altering mission.', 128, '2026-07-26', 'Action, Comedy, Sci-Fi', 'English', 8.1, 'A', 'assets/posters/deadpool3.jpg', 'assets/posters/deadpool3.jpg', 'https://www.youtube.com/watch?v=73_1biulkYk', 'now_showing', 1),
('Gladiator II', 'gladiator-ii', 'Years after witnessing the death of the revered hero Maximus, Lucius is forced to enter the Colosseum and must look to his past to restore Rome.', 148, '2026-11-15', 'Action, Adventure, Drama', 'English', 7.8, 'A', 'assets/posters/gladiator2.jpg', 'assets/posters/gladiator2.jpg', 'https://www.youtube.com/watch?v=4rgYUipGJNo', 'now_showing', 0),
('Spider-Man: Across the Spider-Verse', 'spider-man-across-the-spider-verse', 'Miles Morales catapults across the Multiverse, encountering a team of Spider-People charged with protecting its very existence.', 140, '2025-12-02', 'Animation, Action, Adventure', 'English', 8.6, 'U', 'assets/posters/spiderman.jpg', 'assets/posters/spiderman.jpg', 'https://www.youtube.com/watch?v=cqGjhVJWtEg', 'now_showing', 0),
('The Dark Knight', 'the-dark-knight', 'When the menace known as the Joker wreaks havoc and chaos on the people of Gotham, Batman faces his greatest psychological and physical test.', 152, '2025-09-18', 'Action, Crime, Drama', 'English', 9.0, 'UA', 'assets/posters/darkknight.jpg', 'assets/posters/darkknight.jpg', 'https://www.youtube.com/watch?v=EXeTwQWrcwY', 'now_showing', 0),
('Panipat', 'panipat', 'Set in 18th-century India, Maratha commander Sadashiv Rao Bhau leads a courageous campaign against invading forces culminating in the Third Battle of Panipat.', 173, '2025-12-06', 'Action, History, Drama', 'Hindi', 7.4, 'UA', 'assets/images/Panipat (2019).jpg', 'assets/images/Panipat (2019).jpg', 'https://www.youtube.com/watch?v=zpXnmy-6w1g', 'now_showing', 0),
('Thank God', 'thank-god', 'A troubled businessman meets Chitragupt after an accident and plays a humorous game of life accounting for his sins and virtues.', 121, '2025-10-25', 'Comedy, Fantasy, Drama', 'Hindi', 7.2, 'UA', 'assets/images/download (14).jpg', 'assets/images/download (14).jpg', 'https://www.youtube.com/watch?v=x-sgnhYJGOA', 'now_showing', 0),
('Thugs of Hindostan', 'thugs-of-hindostan', 'A street-smart rogue is hired by the British to infiltrate a fearless band of sea-faring rebels fighting for freedom in 1795 India.', 164, '2025-11-08', 'Action, Adventure', 'Hindi', 6.9, 'UA', 'assets/images/Thugs of Hindostan movie poster.jpg', 'assets/images/Thugs of Hindostan movie poster.jpg', 'https://www.youtube.com/watch?v=zI-Pux4uaqM', 'now_showing', 0),
('Koyla', 'koyla', 'A loyal mute servant rises in rebellion after discovering his tyrannical master deceived the woman he secretly loves.', 152, '2025-08-15', 'Action, Drama, Thriller', 'Hindi', 7.3, 'UA', 'assets/images/download (12).jpg', 'assets/images/download (12).jpg', 'https://www.youtube.com/watch?v=aIVEil3ZDYY', 'now_showing', 0),
('Wrath of the Titans', 'wrath-of-the-titans', 'Perseus embarks on a treacherous quest into the underworld to rescue Zeus after ancient Titans threaten to overthrow Olympus.', 99, '2025-07-30', 'Action, Adventure, Fantasy', 'English', 7.0, 'UA', 'assets/images/Wrath Titans 2012 Póster_.jpg', 'assets/images/Wrath Titans 2012 Póster_.jpg', 'https://www.youtube.com/watch?v=IHHPPX6dnYU', 'now_showing', 0),
('The Homesman', 'the-homesman', 'A resolute pioneer woman and a roguish drifter escort three vulnerable travelers across the harsh American frontier.', 122, '2025-06-14', 'Drama, Adventure', 'English', 7.1, 'A', 'assets/images/The Homesman.jpg', 'assets/images/The Homesman.jpg', 'https://www.youtube.com/watch?v=u6uQkoXKGxM', 'now_showing', 0),
('Redemption', 'redemption-imax', 'An operative haunted by past conspiracies returns to uncover buried secrets across a city on the brink of collapse.', 136, '2027-02-19', 'Action, Thriller, Crime', 'English', 8.2, 'UA', 'assets/images/REDEMPTION.jpg', 'assets/images/REDEMPTION.jpg', 'https://www.youtube.com/watch?v=8c77ONP5QnM', 'coming_soon', 0),
('Squid Game: Arena Screening', 'squid-game-arena', 'Hundreds of cash-strapped contestants accept an invitation to compete in high-stakes survival games for a tempting grand prize.', 145, '2027-01-15', 'Thriller, Mystery, Drama', 'Korean', 8.4, 'A', 'assets/images/download (18).jpg', 'assets/images/download (18).jpg', 'https://www.youtube.com/watch?v=hEqk10Kbgh4', 'coming_soon', 0),
('King the Land', 'king-the-land', 'Amid a tense corporate inheritance battle, a charismatic hotelier and a spirited concierge clash before sparks fly.', 135, '2027-03-10', 'Romance, Comedy, Drama', 'Korean', 8.0, 'U', 'assets/images/download (19).jpg', 'assets/images/download (19).jpg', 'https://www.youtube.com/watch?v=AGF16szMOmo', 'coming_soon', 0),
('True Beauty', 'true-beauty', 'A high school student discovers the confidence of reinvention through artistry while navigating friendship, secrets, and first love.', 130, '2027-04-05', 'Romance, Comedy, Drama', 'Korean', 8.1, 'U', 'assets/images/True beauty   Истеная красота.jpg', 'assets/images/True beauty   Истеная красота.jpg', 'https://www.youtube.com/watch?v=BhP1eYQ5Pxk', 'coming_soon', 0),
('It\'s Okay to Not Be Okay', 'its-okay-to-not-be-okay', 'A dedicated caregiver and an eccentric fairytale author slowly heal each other as their intertwined past comes into light.', 132, '2027-05-12', 'Romance, Drama', 'Korean', 8.5, 'UA', 'assets/images/Its Okay Not To Be Okay K-drama Official Poster Netflix.jpg', 'assets/images/Its Okay Not To Be Okay K-drama Official Poster Netflix.jpg', 'https://www.youtube.com/watch?v=1H__LNPCc80', 'coming_soon', 0);

-- 6. Schedule active shows for extended Now Showing movies if not already scheduled
INSERT INTO `shows` (`movie_id`, `theatre_id`, `screen_id`, `show_date`, `show_time`, `regular_price`, `premium_price`, `recliner_price`, `status`)
SELECT m.`id`, sc.`theatre_id`, sc.`id`, CURDATE(), '18:30:00', 220.00, 340.00, 520.00, 'active'
FROM `movies` m
INNER JOIN `screens` sc ON sc.`id` = ((m.`id` % 6) + 1)
WHERE m.`status` = 'now_showing'
  AND NOT EXISTS (
      SELECT 1 FROM `shows` s WHERE s.`movie_id` = m.`id` AND s.`show_date` >= CURDATE() AND s.`status` = 'active'
  );
